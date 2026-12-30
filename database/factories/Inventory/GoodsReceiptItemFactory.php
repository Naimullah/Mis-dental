<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\GoodsReceiptItem;
use App\Models\Inventory\PurchaseOrderItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<GoodsReceiptItem> */
final class GoodsReceiptItemFactory extends Factory
{
    protected $model = GoodsReceiptItem::class;

    public function definition(): array
    {
        return ['quantity_base' => '1.0000'];
    }

    /** The item and cost always come from the order line. Pass a lot when the item tracks lots. */
    public function forLine(GoodsReceipt $receipt, PurchaseOrderItem $line, int $locationId): static
    {
        return $this->state([
            'clinic_id' => $receipt->clinic_id, 'goods_receipt_id' => $receipt->id,
            'purchase_order_item_id' => $line->id, 'item_id' => $line->item_id,
            'unit_cost_snapshot' => $line->unit_cost_snapshot, 'stock_location_id' => $locationId,
        ]);
    }
}
