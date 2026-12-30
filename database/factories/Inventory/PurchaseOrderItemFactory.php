<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\PurchaseOrderItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PurchaseOrderItem> */
final class PurchaseOrderItemFactory extends Factory
{
    protected $model = PurchaseOrderItem::class;

    public function definition(): array
    {
        return ['quantity' => '1.0000', 'unit_cost_snapshot' => '12.5000', 'expected_on' => now()->addWeek()->toDateString()];
    }
}
