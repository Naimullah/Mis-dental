<?php

namespace Database\Factories\MedicalConditions;

use App\Models\MedicalConditions\MedicalCondition;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MedicalCondition> */
class MedicalConditionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->regexify('TEST_[A-Z]{12}'),
            'name' => 'Synthetic condition '.fake()->unique()->numberBetween(1, 999999),
            'is_active' => false,
        ];
    }
}
