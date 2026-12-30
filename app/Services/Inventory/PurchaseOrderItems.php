<?php

namespace App\Services\Inventory;

use App\Enums\PurchaseOrderStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\MeasurementUnit;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\PurchaseOrderItem;
use App\Models\Users\User;
use App\Policies\PurchaseOrderItemPolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class PurchaseOrderItems
{
    public function __construct(private readonly PurchaseOrderItemPolicy $policy, private readonly AuditTrail $audit) {}

    /** @param array<string,mixed> $data */
    public function save(User $actor, Clinic $clinic, ClinicBranch $branch, int $orderId, array $data, ?int $lineId = null): void
    {
        DB::transaction(function () use ($actor, $clinic, $branch, $orderId, $lineId, $data): void {
            [$order, $branch] = $this->draft($actor, $clinic, $branch, $orderId, $lineId === null ? 'create' : 'update');
            if ($lineId === null) {
                $line = new PurchaseOrderItem;
                $line->clinic_id = $order->clinic_id;
                $line->purchase_order_id = $order->id;
                $line->item_id = (int) $data['item_id'];
            } else {
                $line = $order->lines()->lockForUpdate()->findOrFail($lineId);
            }
            $before = $lineId === null ? [] : $line->getAttributes();
            $line->fill($data);
            $this->validateLine($line, $order, $branch);
            if ($lineId !== null && ! $line->isDirty()) {
                return;
            }
            if (DB::getDriverName() === 'sqlite') {
                // Large decimals can round past the column limit before the post-save check runs.
                foreach (['quantity', 'unit_cost_snapshot'] as $field) {
                    $value = (string) $data[$field];
                    if (strlen($value) <= 15) {
                        continue;
                    }
                    $numeric = DB::scalar('SELECT CAST(? AS NUMERIC)', [$value]);
                    if (! BigDecimal::of($value)->isEqualTo((string) $numeric)) {
                        $this->fail($field, 'This value cannot be stored accurately.');
                    }
                }
            }
            if (! $line->save()) {
                throw new RuntimeException('Could not save purchase order line.');
            }
            // SQLite may narrow a NUMERIC value. Compare the stored values before committing.
            $stored = $order->lines()->findOrFail($line->id);
            foreach (['quantity', 'unit_cost_snapshot'] as $field) {
                if (! BigDecimal::of((string) $data[$field])->isEqualTo($stored->getAttribute($field))) {
                    $this->fail($field, 'This value cannot be stored accurately.');
                }
            }
            $this->record($actor, $stored, $lineId === null ? 'created' : 'updated', $before);
        });
    }

    public function archive(User $actor, Clinic $clinic, ClinicBranch $branch, int $orderId, int $lineId): void
    {
        $this->changeArchive($actor, $clinic, $branch, $orderId, $lineId, false);
    }

    public function restore(User $actor, Clinic $clinic, ClinicBranch $branch, int $orderId, int $lineId): void
    {
        $this->changeArchive($actor, $clinic, $branch, $orderId, $lineId, true);
    }

    private function changeArchive(User $actor, Clinic $clinic, ClinicBranch $branch, int $orderId, int $lineId, bool $restore): void
    {
        DB::transaction(function () use ($actor, $clinic, $branch, $orderId, $lineId, $restore): void {
            [$order, $branch] = $this->draft($actor, $clinic, $branch, $orderId, $restore ? 'restore' : 'archive');
            $query = $order->lines();
            if ($restore) {
                $query->onlyTrashed();
            }
            $line = $query->lockForUpdate()->findOrFail($lineId);
            if (in_array($lineId, config("purchase_order_items.held_ids.{$clinic->id}", []), true)
                || in_array($orderId, config("purchase_orders.held_ids.{$clinic->id}", []), true)
                || in_array($order->po_no, config("purchase_orders.protected_codes.{$clinic->id}", []), true)
                || $this->hasReceipts($line)) {
                $this->fail('status', 'This order line is protected or in use.');
            }
            if ($restore) {
                $this->validateLine($line, $order, $branch);
            }
            $before = $line->getAttributes();
            if (! ($restore ? $line->restore() : $line->delete())) {
                throw new RuntimeException('Could not change order line archive state.');
            }
            $this->record($actor, $line, $restore ? 'restored' : 'archived', $before);
        });
    }

    private function hasReceipts(PurchaseOrderItem $line): bool
    {
        if (! Schema::hasTable('goods_receipt_items')) {
            return false;
        }

        return ! Schema::hasColumns('goods_receipt_items', ['clinic_id', 'purchase_order_item_id'])
            || DB::table('goods_receipt_items')->where('clinic_id', $line->clinic_id)->where('purchase_order_item_id', $line->id)->exists();
    }

    /** @return array{PurchaseOrder, ClinicBranch} */
    private function draft(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, string $action): array
    {
        $current = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
        $location = ClinicBranch::where('clinic_id', $current->id)->sharedLock()->findOrFail($branch->id);
        abort_unless($this->policy->abilities($actor, $current, $location)[$action] ?? false, 403);
        $order = PurchaseOrder::where('clinic_id', $current->id)->where('branch_id', $location->id)->lockForUpdate()->findOrFail($id);
        if ($order->status !== PurchaseOrderStatus::Draft) {
            $this->fail('status', 'Only draft orders allow this action.');
        }

        return [$order, $location];
    }

    /** Called under the parent lock in the approval transaction. */
    public function validateApproval(User $actor, Clinic $clinic, ClinicBranch $branch, PurchaseOrder $order): void
    {
        abort_unless($this->policy->abilities($actor, $clinic, $branch)['view'], 403);
        $lines = $order->lines()->orderBy('item_id')->lockForUpdate()->get();
        if ($lines->isEmpty()) {
            $this->fail('status', 'Approval requires order lines with positive quantities.');
        }
        foreach ($lines as $line) {
            $this->validateLine($line, $order, $branch);
        }
    }

    public function validateHeader(PurchaseOrder $order, ClinicBranch $branch): void
    {
        if (! $order->isDirty(['currency_code', 'ordered_at']) || ! Schema::hasTable('purchase_order_items')) {
            return;
        }

        if ($order->isDirty('currency_code') && $order->lines()->withTrashed()->exists()) {
            $this->fail('currency_code', 'An order with lines must keep its currency.');
        }
        if ($order->isDirty('ordered_at') && $order->lines()->where('expected_on', '<', $this->orderDate($order, $branch))->exists()) {
            $this->fail('ordered_at', 'The order date cannot follow an expected delivery.');
        }
    }

    public function orderDate(PurchaseOrder $order, ClinicBranch $branch): string
    {
        return $order->ordered_at->setTimezone($branch->time_zone ?? 'UTC')->toDateString();
    }

    private function validateLine(PurchaseOrderItem $line, PurchaseOrder $order, ClinicBranch $branch): void
    {
        $item = InventoryItem::where('clinic_id', $order->clinic_id)->where('is_active', true)->sharedLock()->find($line->item_id);
        if (! $item) {
            $this->fail('item_id', 'Choose an active item in this clinic.');
        }
        $precision = min(4, MeasurementUnit::query()->sharedLock()->findOrFail($item->base_unit_code)->precision);
        $quantity = BigDecimal::of($line->quantity);
        if (! $quantity->isPositive() || $quantity->strippedOfTrailingZeros()->getScale() > $precision) {
            throw ValidationException::withMessages(['quantity' => __('This unit allows up to :places decimal places.', ['places' => $precision])]);
        }
        if ($line->expected_on < $this->orderDate($order, $branch)) {
            $this->fail('expected_on', 'Delivery cannot be before the order date in this branch.');
        }
    }

    /** @param array<string,mixed> $before */
    private function record(User $actor, PurchaseOrderItem $line, string $event, array $before): void
    {
        $log = $this->audit->record('purchase_order_item.'.$event, 'purchase_order_item', $line->id, $actor, clinicId: $line->clinic_id);
        $changes = [];
        foreach ($line->getAttributes() as $key => $value) {
            $changes[$key] = [isset($before[$key]) ? (string) $before[$key] : null, $value === null ? null : (string) $value];
        }
        $this->audit->recordChanges($log, $changes);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }
}
