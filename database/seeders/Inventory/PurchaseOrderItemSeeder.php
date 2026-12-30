<?php

namespace Database\Seeders\Inventory;

use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\PurchaseOrderItem;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class PurchaseOrderItemSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        DB::transaction(function () use ($audit): void {
            $orders = PurchaseOrder::where('status', 'draft')->where('po_no', 'like', 'DEMO-PO-%')->lockForUpdate()->get();
            foreach ($orders as $order) {
                if ($order->po_no !== 'DEMO-PO-'.$order->branch_id || $order->lines()->withTrashed()->exists()) {
                    continue;
                }
                $item = InventoryItem::where('clinic_id', $order->clinic_id)->where('is_active', true)->orderBy('id')->first();
                if ($item) {
                    $line = PurchaseOrderItem::factory()->create([
                        'clinic_id' => $order->clinic_id, 'purchase_order_id' => $order->id, 'item_id' => $item->id,
                        'expected_on' => $order->ordered_at->addWeek()->toDateString(),
                    ]);
                    $audit->record('purchase_order_item.seeded', 'purchase_order_item', $line->id, source: 'console', clinicId: $order->clinic_id);
                }
            }
        });
    }
}
