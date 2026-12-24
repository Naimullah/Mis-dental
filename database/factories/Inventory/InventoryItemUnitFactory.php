<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\InventoryItemUnit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data only. Give clinic_id, item_id of that clinic and unit_code.
 *
 * @extends Factory<InventoryItemUnit>
 */
class InventoryItemUnitFactory extends Factory
{
    protected $model = InventoryItemUnit::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['base_units_per_unit' => '10', 'barcode' => null];
    }
}
