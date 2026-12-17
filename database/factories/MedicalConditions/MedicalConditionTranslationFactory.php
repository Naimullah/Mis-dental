<?php

namespace Database\Factories\MedicalConditions;

use App\Models\MedicalConditions\MedicalCondition;
use App\Models\MedicalConditions\MedicalConditionTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MedicalConditionTranslation> */
class MedicalConditionTranslationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'condition_id' => MedicalCondition::factory(),
            'locale_code' => 'en',
            'display_name' => 'Synthetic label '.fake()->unique()->numberBetween(1, 999999),
            'description' => null,
        ];
    }
}
