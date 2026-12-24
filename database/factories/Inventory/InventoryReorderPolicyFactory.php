<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\InventoryReorderPolicy;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Supply clinic_id, item_id and stock_location_id from the same clinic.
 *
 * @extends Factory<InventoryReorderPolicy>
 */
final class InventoryReorderPolicyFactory extends Factory
{
    protected $model = InventoryReorderPolicy::class;

    public function definition(): array
    {
        return ['minimum_quantity' => '5', 'reorder_quantity' => '10'];
    }
}
