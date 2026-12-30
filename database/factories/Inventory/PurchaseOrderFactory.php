<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\PurchaseOrder;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PurchaseOrder> */
final class PurchaseOrderFactory extends Factory
{
    protected $model = PurchaseOrder::class;

    public function definition(): array
    {
        return [
            'po_no' => fake()->unique()->bothify('PO-########'),
            'ordered_at' => now()->utc(),
            'currency_code' => 'AFN',
        ];
    }
}
