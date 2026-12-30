<?php

namespace App\Services\Inventory;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\StockTransactionType;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\GoodsReceiptItem;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\Supplier;
use App\Models\Users\User;
use App\Policies\GoodsReceiptItemPolicy;
use App\Policies\GoodsReceiptPolicy;
use App\Services\Audit\AuditTrail;
use Brick\Math\BigDecimal;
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
        $this->transition($actor, $clinic, $branch, $id, null);
    }

    public function reverse(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, string $reason): void
    {
        $this->transition($actor, $clinic, $branch, $id, $reason);
    }

    private function transition(User $actor, Clinic $clinic, ClinicBranch $branch, int $id, ?string $reason): void
    {
        DB::transaction(function () use ($actor, $clinic, $branch, $id, $reason): void {
            $reverse = $reason !== null;
            $this->authorize($actor, $clinic, $branch, $reverse ? 'reverse' : 'post');
            $receipt = $this->locked($clinic, $branch, $id);
            $target = $reverse ? GoodsReceiptStatus::Reversed : GoodsReceiptStatus::Posted;
            if ($receipt->status === $target) {
                return;
            }
            if ($receipt->status !== ($reverse ? GoodsReceiptStatus::Posted : GoodsReceiptStatus::Draft)) {
                $this->fail('status', 'This action is invalid for the current receipt status.');
            }
            abort_unless(app(GoodsReceiptItemPolicy::class)->abilities($actor, $clinic, $branch)['view'], 403);
            $order = PurchaseOrder::where('clinic_id', $clinic->id)->where('branch_id', $branch->id)->lockForUpdate()->findOrFail($receipt->purchase_order_id);
            if (! $reverse && ! $this->eligibleOrders($clinic, $branch)->whereKey($order->id)->exists()) {
                $this->fail('status', 'Choose an eligible purchase order in this branch.');
            }
            $ordered = $order->lines()->where('clinic_id', $clinic->id)->lockForUpdate()->get()->keyBy('id');
            $source = GoodsReceiptItem::where('clinic_id', $clinic->id)->where('goods_receipt_id', $id)->orderBy('id')->lockForUpdate()->get();
            $values = [];
            $totals = [];
            $prior = DB::table('goods_receipt_items as d')->join('goods_receipts as r', 'r.id', '=', 'd.goods_receipt_id')
                ->where('d.clinic_id', $clinic->id)->where('r.clinic_id', $clinic->id)->where('r.branch_id', $branch->id)
                ->where('r.purchase_order_id', $order->id)->where('r.id', '<>', $id)->where('r.status', 'posted')
                ->get(['d.purchase_order_item_id', 'd.quantity_base']);
            foreach ($prior as $line) {
                $key = $line->purchase_order_item_id;
                $totals[$key] = ($totals[$key] ?? BigDecimal::zero())->plus((string) $line->quantity_base);
            }
            foreach ($source as $line) {
                $key = $line->purchase_order_item_id;
                $original = $ordered->get($key);
                if (! $original || $original->item_id !== $line->item_id || $original->unit_cost_snapshot !== $line->unit_cost_snapshot) {
                    $this->fail('status', 'Check the source lines before posting.');
                }
                if (! $reverse) {
                    $totals[$key] = ($totals[$key] ?? BigDecimal::zero())->plus($line->quantity_base);
                }
                $values[] = ['item_id' => $line->item_id, 'lot_id' => $line->lot_id, 'stock_location_id' => $line->stock_location_id,
                    'quantity_delta_base' => $line->quantity_base, 'unit_cost_snapshot' => $line->unit_cost_snapshot];
            }
            $complete = true;
            foreach ($ordered as $line) {
                $received = $totals[$line->id] ?? BigDecimal::zero();
                if ($received->isGreaterThan($line->quantity)) {
                    $this->fail('status', 'The receipt exceeds the remaining order quantity.');
                }
                if ($received->isLessThan($line->quantity)) {
                    $complete = false;
                }
            }
            $currency = $reverse ? null : app(StockTransactionLines::class)->currency($order->currency_code);
            $header = app(StockPosting::class)->source($actor, $branch, StockTransactionType::GoodsReceipt, $id, $values, $currency, $reason);
            $old = $receipt->status->value;
            if (! $reverse) {
                $receipt->received_at = $header->posted_at;
                $receipt->received_by = $actor->id;
            }
            $receipt->status = $target;
            $receipt->saveOrFail();
            $log = $this->audit->record('goods_receipt.'.$target->value, 'goods_receipt', $id, $actor, clinicId: $clinic->id);
            $this->audit->recordChanges($log, ['status' => [$old, $target->value], 'stock_transaction_id' => [null, (string) $header->id],
                'reason' => [null, $reason], 'received_at' => [null, $reverse ? null : $receipt->getRawOriginal('received_at')],
                'received_by' => [null, $reverse ? null : (string) $actor->id]]);
            $progress = ! $totals ? PurchaseOrderStatus::Approved : ($complete ? PurchaseOrderStatus::Received : PurchaseOrderStatus::PartlyReceived);
            if ($progress !== $order->status) {
                $priorStatus = $order->status->value;
                $order->status = $progress;
                $order->saveOrFail();
                $log = $this->audit->record('purchase_order.receiving', 'purchase_order', $order->id, $actor, clinicId: $clinic->id);
                $this->audit->recordChanges($log, ['status' => [$priorStatus, $progress->value]]);
            }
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
