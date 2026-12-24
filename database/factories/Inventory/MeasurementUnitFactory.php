<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\MeasurementUnit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data only.
 *
 * @extends Factory<MeasurementUnit>
 */
class MeasurementUnitFactory extends Factory
{
    protected $model = MeasurementUnit::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['code' => 'unit_'.$this->faker->unique()->numberBetween(1, 999999), 'name' => 'Test unit', 'dimension' => 'count', 'precision' => 0];
    }
}
