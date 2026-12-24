<?php

namespace Database\Factories\FindingCodes;

use App\Models\FindingCodes\FindingCode;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<FindingCode> Synthetic codes only; they are inactive and never collide with the protected seeded codes. */
class FindingCodeFactory extends Factory
{
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->regexify('TEST_[A-Z]{12}'),
            'english_name' => 'Synthetic finding '.fake()->unique()->numberBetween(1, 999999),
            'is_active' => false,
        ];
    }
}
