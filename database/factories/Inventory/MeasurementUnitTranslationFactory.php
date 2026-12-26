<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\MeasurementUnitTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data only. Give unit_code.
 *
 * @extends Factory<MeasurementUnitTranslation>
 */
class MeasurementUnitTranslationFactory extends Factory
{
    protected $model = MeasurementUnitTranslation::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['locale_code' => 'fa-AF', 'display_name' => 'واحد آزمایشی', 'short_label' => 'واحد'];
    }
}
