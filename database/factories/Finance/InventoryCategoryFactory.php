<?php

namespace Database\Factories\Finance;

use App\Models\Finance\InventoryCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<InventoryCategory> */
class InventoryCategoryFactory extends Factory
{
    protected $model = InventoryCategory::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'clinic_id' => 1,
            'code' => 'CAT_'.$this->faker->unique()->numberBetween(1, 999999),
            'name' => 'Test inventory category',
        ];
    }
}
