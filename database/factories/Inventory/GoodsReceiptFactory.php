<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\PurchaseOrder;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<GoodsReceipt> */
final class GoodsReceiptFactory extends Factory
{
    protected $model = GoodsReceipt::class;

    public function definition(): array
    {
        return ['receipt_no' => 'GR-'.fake()->unique()->numerify('########')];
    }

    public function forOrder(PurchaseOrder $order): static
    {
        return $this->state([
            'clinic_id' => $order->clinic_id, 'branch_id' => $order->branch_id,
            'purchase_order_id' => $order->id, 'supplier_id' => $order->supplier_id,
        ]);
    }
}
