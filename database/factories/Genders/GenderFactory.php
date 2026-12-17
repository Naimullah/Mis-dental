<?php

namespace Database\Factories\Genders;

use App\Models\Genders\Gender;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Gender> */
class GenderFactory extends Factory
{
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->regexify('test_[a-z]{12}'),
            'english_name' => 'Test catalog label',
            'is_active' => true,
        ];
    }
}
