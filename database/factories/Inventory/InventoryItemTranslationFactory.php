<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\InventoryItemTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data only. Give clinic_id and item_id of one clinic.
 *
 * @extends Factory<InventoryItemTranslation>
 */
class InventoryItemTranslationFactory extends Factory
{
    protected $model = InventoryItemTranslation::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['locale_code' => 'fa-AF', 'display_name' => 'قلم آزمایشی', 'description' => null];
    }
}
