<?php

namespace Database\Factories\Teeth;

use App\Models\Teeth\ToothSurface;
use App\Models\Teeth\ToothSurfaceTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ToothSurfaceTranslation> */
final class ToothSurfaceTranslationFactory extends Factory
{
    public function definition(): array
    {
        return ['surface_id' => ToothSurface::factory(), 'locale_code' => 'en', 'display_name' => 'Example surface'];
    }
}
