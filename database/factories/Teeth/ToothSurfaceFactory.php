<?php

namespace Database\Factories\Teeth;

use App\Models\Teeth\ToothSurface;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ToothSurface> */
final class ToothSurfaceFactory extends Factory
{
    public function definition(): array
    {
        return ['code' => fake()->unique()->bothify('DEMO_####'), 'name' => 'Demo surface'];
    }
}
