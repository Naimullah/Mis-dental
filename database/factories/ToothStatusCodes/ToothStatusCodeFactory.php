<?php

namespace Database\Factories\ToothStatusCodes;

use App\Models\ToothStatusCodes\ToothStatusCode;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ToothStatusCode> Synthetic codes only; they are inactive and never collide with the protected seeded codes. */
class ToothStatusCodeFactory extends Factory
{
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->regexify('TEST_[A-Z]{12}'),
            'english_name' => 'Synthetic tooth status '.fake()->unique()->numberBetween(1, 999999),
            'is_active' => false,
        ];
    }
}
