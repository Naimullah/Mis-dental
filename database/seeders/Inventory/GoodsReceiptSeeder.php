<?php

namespace Database\Seeders\Inventory;

use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\PurchaseOrder;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class GoodsReceiptSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        DB::transaction(function () use ($audit): void {
            // Demo orders still require actual approval before any receipt can be created.
            $orders = PurchaseOrder::where('status', 'approved')->where('po_no', 'like', 'DEMO-PO-%')
                ->whereExists(fn ($q) => $q->from('clinic_branches as b')->join('clinics as c', 'c.id', '=', 'b.clinic_id')
                    ->whereColumn('b.id', 'purchase_orders.branch_id')->whereColumn('b.clinic_id', 'purchase_orders.clinic_id')
                    ->where('b.status', 'active')->where('c.status', 'active'))
                ->where(fn ($q) => $q->whereNull('supplier_id')->orWhereExists(fn ($s) => $s->from('suppliers')
                    ->whereColumn('suppliers.id', 'purchase_orders.supplier_id')->whereColumn('suppliers.clinic_id', 'purchase_orders.clinic_id')
                    ->where('suppliers.status', 'active')->whereNull('suppliers.deleted_at')))
                ->lockForUpdate()->get();
            foreach ($orders as $order) {
                if ($order->po_no !== 'DEMO-PO-'.$order->branch_id) {
                    continue;
                }
                $number = 'DEMO-GR-'.$order->branch_id;
                if (GoodsReceipt::where('clinic_id', $order->clinic_id)
                    ->where(fn ($q) => $q->where('purchase_order_id', $order->id)->orWhere('receipt_no', $number))->exists()) {
                    continue;
                }
                $receipt = GoodsReceipt::factory()->forOrder($order)->create(['receipt_no' => $number]);
                $audit->record('goods_receipt.seeded', 'goods_receipt', $receipt->id, source: 'console', clinicId: $order->clinic_id);
            }
        });
    }
}
