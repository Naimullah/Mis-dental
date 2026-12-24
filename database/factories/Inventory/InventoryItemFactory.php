<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\InventoryItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data only. Give clinic_id, category_id of that clinic and base_unit_code.
 *
 * @extends Factory<InventoryItem>
 */
class InventoryItemFactory extends Factory
{
    protected $model = InventoryItem::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['sku' => 'SKU-'.$this->faker->unique()->numberBetween(1, 999999), 'name' => 'Test item', 'lot_tracking' => false, 'expiry_tracking' => false];
    }
}
