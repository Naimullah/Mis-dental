<?php

namespace Database\Factories\Specialties;

use App\Models\Specialties\Specialty;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Specialty> */
class SpecialtyFactory extends Factory
{
    protected $model = Specialty::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['code' => 'SPEC_'.$this->faker->unique()->numberBetween(1, 999999), 'name' => 'Test specialty', 'is_active' => true];
    }
}
