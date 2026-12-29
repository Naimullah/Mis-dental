<?php

namespace Database\Factories\Laboratory;

use App\Models\Laboratory\LaboratoryServiceTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data only. Give clinic_id and lab_service_id of one clinic.
 *
 * @extends Factory<LaboratoryServiceTranslation>
 */
class LaboratoryServiceTranslationFactory extends Factory
{
    protected $model = LaboratoryServiceTranslation::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['locale_code' => 'fa-AF', 'display_name' => 'خدمت آزمایشی', 'description' => null];
    }
}
