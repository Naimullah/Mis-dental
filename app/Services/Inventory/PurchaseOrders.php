<?php

namespace App\Services\Inventory;

use App\Enums\PurchaseOrderStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\Supplier;
use App\Models\Users\User;
use App\Policies\PurchaseOrderPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class PurchaseOrders
{
    private const TAKEN = 'This order number is already in use, including archived orders.';

    public function __construct(private readonly PurchaseOrderPolicy $policy, private readonly AuditTrail $audit, private readonly PurchaseOrderItems $lines) {}

    /** @param array<string,mixed> $data */
    public function save(User $actor, Clinic $clinic, ClinicBranch $branch, array $data, ?int $id = null): void
    {
        try {
            DB::transaction(function () use ($actor, $clinic, $branch, $data, $id): void {
                $branch = $this->authorize($actor, $clinic, $branch, $id === null ? 'create' : 'update');
                if ($id === null) {
                    $order = new PurchaseOrder;
                    $order->clinic_id = $clinic->id;
                    $order->branch_id = $branch->id;
                    $order->po_no = $data['po_no'];
                } else {
                    $order = $this->locked($clinic, $branch, $id);
                    $this->requireDraft($order);
                }
                $before = $id === null ? [] : $order->getAttributes();
                $order->fill([...$data, 'ordered_at' => Carbon::parse($data['ordered_at'], 'UTC')->toImmutable()]);
                $this->validateReferences($order);
                if ($id !== null) {
                    $this->lines->validateHeader($order, $branch);
                }
                if ($id === null || $order->isDirty()) {
                    if (! $order->save()) {
                        throw new RuntimeException('Could not save purchase order.');
                    }
                    $this->record($actor, $order, $id === null ? 'created' : 'updated', $before);
                }
            });
        } catch (UniqueConstraintViolationException) {
            $this->fail('po_no', self::TAKEN);
        }
    }

    public function approve(User $actor, Clinic $clinic, ClinicBranch $branch, int $id): void
    {
        DB::transaction(function () use ($actor, $clinic, $branch, $id): void {
            $branch = $this->authorize($actor, $clinic, $branch, 'approve');
            $order = $this->locked($clinic, $branch, $id);
            $this->requireDraft($order);
            $this->lines->validateApproval($actor, $clinic, $branch, $order);
            $this->validateReferences($order);
            $before = $order->getAttributes();
            $order->status = PurchaseOrderStatus::Approved;
            $order->approved_by = $actor->id;
            if (! $order->save()) {
                throw new RuntimeException('Could not approve purchase order.');
            }
            $this->record($actor, $order, 'approved', $before);
        });
    }

    public function cancel(User $actor, Clinic $clinic, ClinicBranch $branch, int $id): void
    {
        DB::transaction(function () use ($actor, $clinic, $branch, $id): void {
            $this->authorize($actor, $clinic, $branch, 'cancel');
            $order = $this->locked($clinic, $branch, $id);
            if (! $order->status->canCancel() || $this->linked($order, 'goods_receipts')) {
                $this->fail('status', 'This order cannot be cancelled.');
            }
            $before = $order->getAttributes();
            $order->status = PurchaseOrderStatus::Cancelled;
            if (! $order->save()) {
                throw new RuntimeException('Could not cancel purchase order.');
            }
            $this->record($actor, $order, 'cancelled', $before);
        });
    }

    public function archive(User $actor, Clinic $clinic, ClinicBranch $branch, int $id): void
    {
        $this->changeArchive($actor, $clinic, $branch, $id, false);
    }

    public function restore(User $actor, Clinic $clinic, ClinicBranch $branch, int $id): void
    {
        $this->changeArchive($actor, $clinic, $branch, $id, true);
    }

    private function changeArchive(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, bool $restore): void
    {
        DB::transaction(function () use ($actor, $clinic, $branch, $id, $restore): void {
            $this->authorize($actor, $clinic, $branch, $restore ? 'restore' : 'archive');
            $order = $this->locked($clinic, $branch, $id, $restore);
            $this->requireDraft($order);
            if (in_array($id, config("purchase_orders.held_ids.{$clinic->id}", []), true)
                || in_array($order->po_no, config("purchase_orders.protected_codes.{$clinic->id}", []), true)
                || $this->linked($order, 'purchase_order_items') || $this->linked($order, 'goods_receipts')) {
                $this->fail('status', 'This purchase order is protected or in use.');
            }
            if ($restore) {
                $this->validateReferences($order);
                // The unique key reserves the number across all branches, including archived drafts.
                if (PurchaseOrder::withTrashed()->where('clinic_id', $clinic->id)->where('branch_id', $branch->id)
                    ->where('po_no', $order->po_no)->whereKeyNot($id)->exists()) {
                    $this->fail('po_no', self::TAKEN);
                }
            }
            $before = $order->getAttributes();
            if (! ($restore ? $order->restore() : $order->delete())) {
                throw new RuntimeException('Could not change purchase order archive state.');
            }
            $this->record($actor, $order, $restore ? 'restored' : 'archived', $before);
        });
    }

    private function authorize(User $actor, Clinic $clinic, ClinicBranch $branch, string $action): ClinicBranch
    {
        $current = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
        $location = ClinicBranch::where('clinic_id', $current->id)->sharedLock()->findOrFail($branch->id);
        abort_unless($this->policy->abilities($actor, $current, $location)[$action] ?? false, 403);

        return $location;
    }

    private function locked(Clinic $clinic, ClinicBranch $branch, int $id, bool $archived = false): PurchaseOrder
    {
        $query = PurchaseOrder::where('clinic_id', $clinic->id)->where('branch_id', $branch->id);
        if ($archived) {
            $query->onlyTrashed();
        }

        return $query->lockForUpdate()->findOrFail($id);
    }

    private function requireDraft(PurchaseOrder $order): void
    {
        if ($order->status !== PurchaseOrderStatus::Draft) {
            $this->fail('status', 'Only draft orders allow this action.');
        }
    }

    private function validateReferences(PurchaseOrder $order): void
    {
        if ($order->supplier_id !== null && ! Supplier::where('clinic_id', $order->clinic_id)
            ->where('status', 'active')->sharedLock()->find($order->supplier_id)) {
            $this->fail('supplier_id', 'Choose an active supplier in this clinic.');
        }
        if (! DB::table('currencies')->where('code', $order->currency_code)->where('is_active', true)->sharedLock()->first()) {
            $this->fail('currency_code', 'Choose an active currency.');
        }
    }

    private function linked(PurchaseOrder $order, string $table): bool
    {
        if (! Schema::hasTable($table)) {
            return false;
        }
        // Fail closed until the child schema can be verified.
        if (! Schema::hasColumns($table, ['clinic_id', 'purchase_order_id'])) {
            return true;
        }

        return DB::table($table)->where('clinic_id', $order->clinic_id)->where('purchase_order_id', $order->id)->exists();
    }

    /** @param array<string,mixed> $before */
    private function record(User $actor, PurchaseOrder $order, string $event, array $before): void
    {
        $log = $this->audit->record('purchase_order.'.$event, 'purchase_order', $order->id, $actor, clinicId: $order->clinic_id);
        $changes = [];
        foreach ($order->getAttributes() as $field => $value) {
            $changes[$field] = [isset($before[$field]) ? (string) $before[$field] : null, $value === null ? null : (string) $value];
        }
        $this->audit->recordChanges($log, $changes);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }
}
