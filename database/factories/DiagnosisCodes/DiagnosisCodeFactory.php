<?php

namespace Database\Factories\DiagnosisCodes;

use App\Models\DiagnosisCodes\DiagnosisCode;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DiagnosisCode> Synthetic codes only; they are inactive and never collide with the protected seeded codes. */
class DiagnosisCodeFactory extends Factory
{
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->regexify('TEST_[A-Z]{12}'),
            'english_name' => 'Synthetic diagnosis '.fake()->unique()->numberBetween(1, 999999),
            'is_active' => false,
        ];
    }
}
