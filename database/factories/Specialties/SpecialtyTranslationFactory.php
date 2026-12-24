<?php

namespace Database\Factories\Specialties;

use App\Models\Specialties\Specialty;
use App\Models\Specialties\SpecialtyTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SpecialtyTranslation> */
class SpecialtyTranslationFactory extends Factory
{
    protected $model = SpecialtyTranslation::class;

    public function definition(): array
    {
        return ['specialty_id' => Specialty::factory(), 'locale_code' => 'en', 'display_name' => 'Test specialty', 'description' => null];
    }
}
