<?php

namespace Database\Seeders\Inventory;

use App\Enums\GoodsReceiptStatus;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\GoodsReceiptItem;
use App\Models\Inventory\PurchaseOrderItem;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Opt-in demo data for local and testing databases. Never run by DatabaseSeeder. */
final class GoodsReceiptItemSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }
        // One line on a draft receipt that has none, for an order line whose item tracks no lots.
        foreach (GoodsReceipt::where('status', GoodsReceiptStatus::Draft->value)->orderBy('id')->get() as $receipt) {
            if (GoodsReceiptItem::where('clinic_id', $receipt->clinic_id)->where('goods_receipt_id', $receipt->id)->exists()) {
                continue;
            }
            $line = PurchaseOrderItem::where('purchase_order_items.clinic_id', $receipt->clinic_id)
                ->where('purchase_order_id', $receipt->purchase_order_id)
                ->whereIn('item_id', DB::table('inventory_items')->where('clinic_id', $receipt->clinic_id)
                    ->where('lot_tracking', false)->select('id'))->orderBy('id')->first();
            $location = DB::table('stock_locations')->where('clinic_id', $receipt->clinic_id)
                ->where('branch_id', $receipt->branch_id)->where('status', 'active')->whereNull('deleted_at')->min('id');
            if ($line && $location) {
                GoodsReceiptItem::factory()->forLine($receipt, $line, (int) $location)
                    ->create(['quantity_base' => $line->quantity]);
            }
        }
    }
}
