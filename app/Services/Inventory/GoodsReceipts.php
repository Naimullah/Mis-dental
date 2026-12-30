<?php

namespace App\Services\Inventory;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\Supplier;
use App\Models\Users\User;
use App\Policies\GoodsReceiptPolicy;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class GoodsReceipts
{
    public function __construct(private readonly GoodsReceiptPolicy $policy, private readonly AuditTrail $audit) {}

    /** @return Builder<PurchaseOrder> */
    public function eligibleOrders(Clinic $clinic, ClinicBranch $branch): Builder
    {
        return PurchaseOrder::where('clinic_id', $clinic->id)->where('branch_id', $branch->id)
            ->whereIn('status', [PurchaseOrderStatus::Approved->value, PurchaseOrderStatus::PartlyReceived->value])
            ->where(fn ($query) => $query->whereNull('supplier_id')->orWhereIn('supplier_id',
                Supplier::where('clinic_id', $clinic->id)->where('status', 'active')->select('id')));
    }

    public function save(User $actor, Clinic $clinic, ClinicBranch $branch, string $number, ?int $orderId, ?int $id = null): void
    {
        DB::transaction(function () use ($actor, $clinic, $branch, $number, $orderId, $id): void {
            $this->authorize($actor, $clinic, $branch, $id === null ? 'create' : 'update');
            $receipt = $id === null ? new GoodsReceipt : $this->locked($clinic, $branch, $id);
            if ($receipt->status !== GoodsReceiptStatus::Draft) {
                $this->fail('status', 'Only draft goods receipts can be edited.');
            }

            $order = $this->eligibleOrders($clinic, $branch)->lockForUpdate()->find($id === null ? $orderId : $receipt->purchase_order_id);
            if (! $order || ($order->supplier_id !== null && ! Supplier::where('clinic_id', $clinic->id)
                ->where('status', 'active')->sharedLock()->find($order->supplier_id))) {
                $this->fail('purchase_order_id', 'Choose an eligible purchase order in this branch.');
            }
            $before = $id === null ? [] : $receipt->getAttributes();
            if ($id === null) {
                $receipt->clinic_id = $clinic->id;
                $receipt->branch_id = $branch->id;
                $receipt->purchase_order_id = $order->id;
                $receipt->supplier_id = $order->supplier_id;
            } elseif ($receipt->supplier_id !== $order->supplier_id) {
                $this->fail('purchase_order_id', 'Choose an eligible purchase order in this branch.');
            }
            $receipt->receipt_no = $number;
            if (! $receipt->isDirty()) {
                return;
            }
            try {
                if (! $receipt->save()) {
                    throw new RuntimeException('Could not save goods receipt.');
                }
            } catch (UniqueConstraintViolationException) {
                $this->fail('receipt_no', 'This receipt number is already in use in this clinic.');
            }
            $event = $id === null ? 'goods_receipt.created' : 'goods_receipt.updated';
            $log = $this->audit->record($event, 'goods_receipt', $receipt->id, $actor, clinicId: $clinic->id);
            $changes = [];
            foreach ($receipt->getAttributes() as $key => $value) {
                $changes[$key] = [isset($before[$key]) ? (string) $before[$key] : null, $value === null ? null : (string) $value];
            }
            $this->audit->recordChanges($log, $changes);
        });
    }

    public function post(User $actor, Clinic $clinic, ClinicBranch $branch, int $id): void
    {
        $this->rejectTransition($actor, $clinic, $branch, $id, 'post');
    }

    public function reverse(User $actor, Clinic $clinic, ClinicBranch $branch, int $id): void
    {
        $this->rejectTransition($actor, $clinic, $branch, $id, 'reverse');
    }

    private function rejectTransition(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, string $action): void
    {
        DB::transaction(function () use ($actor, $clinic, $branch, $id, $action): void {
            $this->authorize($actor, $clinic, $branch, $action);
            $receipt = $this->locked($clinic, $branch, $id);
            $required = $action === 'post' ? GoodsReceiptStatus::Draft : GoodsReceiptStatus::Posted;
            if ($receipt->status !== $required) {
                $this->fail('status', 'This action is invalid for the current receipt status.');
            }
            $this->fail('status', 'Posting and reversal require receipt items and stock transactions.');
        });
    }

    private function authorize(User $actor, Clinic $clinic, ClinicBranch $branch, string $action): void
    {
        $current = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
        $location = ClinicBranch::where('clinic_id', $current->id)->sharedLock()->findOrFail($branch->id);
        abort_unless($this->policy->abilities($actor, $current, $location)[$action] ?? false, 403);
    }

    private function locked(Clinic $clinic, ClinicBranch $branch, int $id): GoodsReceipt
    {
        return GoodsReceipt::where('clinic_id', $clinic->id)->where('branch_id', $branch->id)->lockForUpdate()->findOrFail($id);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => __($message)]);
    }
}
