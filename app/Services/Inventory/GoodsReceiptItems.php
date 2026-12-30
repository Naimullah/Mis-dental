<?php

namespace App\Services\Inventory;

use App\Enums\GoodsReceiptStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\GoodsReceiptItem;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryLot;
use App\Models\Inventory\MeasurementUnit;
use App\Models\Inventory\PurchaseOrderItem;
use App\Models\Users\User;
use App\Policies\GoodsReceiptItemPolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class GoodsReceiptItems
{
    public function __construct(private readonly GoodsReceiptItemPolicy $policy, private readonly AuditTrail $audit) {}

    /** Active stock locations of the receipt's branch. */
    public function locations(Clinic $clinic, ClinicBranch $branch): Builder
    {
        return DB::table('stock_locations')->where('clinic_id', $clinic->id)->where('branch_id', $branch->id)
            ->where('status', 'active')->whereNull('deleted_at');
    }

    public function today(ClinicBranch $branch): string
    {
        return now($branch->time_zone ?? 'UTC')->toDateString();
    }

    /** @param array<string,mixed> $data */
    public function save(User $actor, Clinic $clinic, ClinicBranch $branch, int $receiptId, array $data, ?int $lineId = null): void
    {
        DB::transaction(function () use ($actor, $clinic, $branch, $receiptId, $data, $lineId): void {
            [$receipt, $location] = $this->draft($actor, $clinic, $branch, $receiptId, $lineId === null ? 'create' : 'update');
            $line = $lineId === null ? new GoodsReceiptItem : $this->locked($receipt, $lineId);
            $ordered = PurchaseOrderItem::where('clinic_id', $receipt->clinic_id)->where('purchase_order_id', $receipt->purchase_order_id)
                ->sharedLock()->find($lineId === null ? (int) $data['purchase_order_item_id'] : $line->purchase_order_item_id);
            if (! $ordered) {
                $this->fail('purchase_order_item_id', 'Choose a line of this receipt\'s order.');
            }
            $before = $lineId === null ? [] : $line->getAttributes();
            if ($lineId === null) {
                $line->clinic_id = $receipt->clinic_id;
                $line->goods_receipt_id = $receipt->id;
                $line->purchase_order_item_id = $ordered->id;
                $line->item_id = $ordered->item_id;
                $line->unit_cost_snapshot = $ordered->unit_cost_snapshot;
            }
            $line->fill(['lot_id' => $data['lot_id'] ?? null, 'stock_location_id' => (int) $data['stock_location_id'],
                'quantity_base' => (string) $data['quantity_base']]);
            $this->validateLine($line, $ordered, $location, (string) $data['quantity_base']);
            if ($lineId !== null && ! $line->isDirty()) {
                return;
            }
            if ($lineId !== null && $this->billed($line, standingOnly: true)) {
                $this->fail('status', 'This receipt line is on a supplier invoice and cannot be changed.');
            }
            if (! $line->save()) {
                throw new RuntimeException('Could not save goods receipt line.');
            }
            // SQLite may narrow a NUMERIC value. Compare the stored value before committing.
            $stored = $this->locked($receipt, $line->id);
            if (! BigDecimal::of((string) $data['quantity_base'])->isEqualTo($stored->quantity_base)) {
                $this->fail('quantity_base', 'This value cannot be stored accurately.');
            }
            $this->record($actor, $stored, $lineId === null ? 'created' : 'updated', $before, $stored->getAttributes());
        });
    }

    public function remove(User $actor, Clinic $clinic, ClinicBranch $branch, int $receiptId, int $lineId): void
    {
        DB::transaction(function () use ($actor, $clinic, $branch, $receiptId, $lineId): void {
            [$receipt] = $this->draft($actor, $clinic, $branch, $receiptId, 'update');
            $line = $this->locked($receipt, $lineId);
            $before = $line->getAttributes();
            // A void invoice keeps its lines, so a receipt line once billed is never removed.
            if ($this->billed($line, standingOnly: false)) {
                $this->fail('status', 'This receipt line is on a supplier invoice and cannot be removed.');
            }
            if (! $line->delete()) {
                throw new RuntimeException('Could not remove goods receipt line.');
            }
            $this->record($actor, $line, 'removed', $before, []);
        });
    }

    private function billed(GoodsReceiptItem $line, bool $standingOnly): bool
    {
        return Schema::hasTable('supplier_invoice_items') && DB::table('supplier_invoice_items as i')
            ->join('supplier_invoices as v', fn ($join) => $join->on('v.clinic_id', '=', 'i.clinic_id')->on('v.id', '=', 'i.supplier_invoice_id'))
            ->where(['i.clinic_id' => $line->clinic_id, 'i.goods_receipt_item_id' => $line->id])
            ->when($standingOnly, fn ($query) => $query->where('v.status', '!=', 'void'))->exists();
    }

    /** @return array{GoodsReceipt, ClinicBranch} */
    private function draft(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, string $action): array
    {
        $current = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
        $location = ClinicBranch::where('clinic_id', $current->id)->sharedLock()->findOrFail($branch->id);
        abort_unless($this->policy->abilities($actor, $current, $location)[$action] ?? false, 403);
        $receipt = GoodsReceipt::where('clinic_id', $current->id)->where('branch_id', $location->id)->lockForUpdate()->findOrFail($id);
        if ($receipt->status !== GoodsReceiptStatus::Draft) {
            $this->fail('status', 'Only draft goods receipts can be edited.');
        }

        return [$receipt, $location];
    }

    private function locked(GoodsReceipt $receipt, int $id): GoodsReceiptItem
    {
        return GoodsReceiptItem::where('clinic_id', $receipt->clinic_id)->where('goods_receipt_id', $receipt->id)
            ->lockForUpdate()->findOrFail($id);
    }

    private function validateLine(GoodsReceiptItem $line, PurchaseOrderItem $ordered, ClinicBranch $branch, string $entered): void
    {
        $item = InventoryItem::where('clinic_id', $line->clinic_id)->sharedLock()->findOrFail($line->item_id);
        $precision = min(4, MeasurementUnit::query()->sharedLock()->findOrFail($item->base_unit_code)->precision);
        $quantity = BigDecimal::of($entered);
        if (! $quantity->isPositive() || $quantity->strippedOfTrailingZeros()->getScale() > $precision) {
            throw ValidationException::withMessages(['quantity_base' => __('This unit allows up to :places decimal places.', ['places' => $precision])]);
        }
        $others = GoodsReceiptItem::where('clinic_id', $line->clinic_id)->where('goods_receipt_id', $line->goods_receipt_id)
            ->where('purchase_order_item_id', $ordered->id)->when($line->exists, fn ($query) => $query->whereKeyNot($line->id))
            ->pluck('quantity_base')->reduce(fn (BigDecimal $sum, $value) => $sum->plus((string) $value), BigDecimal::zero());
        if ($others->plus($quantity)->isGreaterThan((string) $ordered->quantity)) {
            $this->fail('quantity_base', 'The receipt lines cannot exceed the ordered quantity.');
        }
        if (! $this->locations(Clinic::findOrFail($line->clinic_id), $branch)->where('id', $line->stock_location_id)->sharedLock()->exists()) {
            $this->fail('stock_location_id', 'Choose an active location in this branch.');
        }
        if (! $item->lot_tracking) {
            if ($line->lot_id !== null) {
                $this->fail('lot_id', 'This item does not use lots.');
            }

            return;
        }
        $lot = $line->lot_id === null ? null : InventoryLot::where('clinic_id', $line->clinic_id)
            ->where('item_id', $line->item_id)->sharedLock()->find($line->lot_id);
        if (! $lot) {
            $this->fail('lot_id', 'Choose a lot of this item.');
        }
        if ($lot->expiredOn($this->today($branch))) {
            $this->fail('lot_id', 'Expired lots cannot be used.');
        }
    }

    /**
     * @param  array<string,mixed>  $before
     * @param  array<string,mixed>  $after
     */
    private function record(User $actor, GoodsReceiptItem $line, string $event, array $before, array $after): void
    {
        $log = $this->audit->record('goods_receipt_item.'.$event, 'goods_receipt_item', $line->id, $actor, clinicId: $line->clinic_id);
        $changes = [];
        foreach (array_keys($before + $after) as $key) {
            $changes[$key] = [isset($before[$key]) ? (string) $before[$key] : null, isset($after[$key]) ? (string) $after[$key] : null];
        }
        $this->audit->recordChanges($log, $changes);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }
}
