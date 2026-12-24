<?php

namespace Database\Factories\AdministrativeAreas;

use App\Models\AdministrativeAreas\AdministrativeArea;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AdministrativeArea> */
final class AdministrativeAreaFactory extends Factory
{
    /** Use an existing country or override country_code with a fixture. */
    public function definition(): array
    {
        return [
            'country_code' => 'AF', 'parent_id' => null, 'level_code' => 'province',
            'area_code' => fake()->unique()->bothify('TEST-####-??'),
            'canonical_name' => fake()->city(), 'is_active' => true,
        ];
    }
}
