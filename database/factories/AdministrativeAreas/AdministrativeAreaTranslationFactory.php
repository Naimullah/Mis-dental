<?php

namespace Database\Factories\AdministrativeAreas;

use App\Models\AdministrativeAreas\AdministrativeArea;
use App\Models\AdministrativeAreas\AdministrativeAreaTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AdministrativeAreaTranslation> */
final class AdministrativeAreaTranslationFactory extends Factory
{
    /** Provide an existing country and locale or override area_id and locale_code. */
    public function definition(): array
    {
        return [
            'area_id' => AdministrativeArea::factory(),
            'locale_code' => 'en',
            'display_name' => fake()->city(),
        ];
    }
}
