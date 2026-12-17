<?php

namespace Database\Factories\ConsentTemplates;

use App\Models\Clinics\Clinic;
use App\Models\ConsentTemplates\ConsentTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ConsentTemplate> */
class ConsentTemplateFactory extends Factory
{
    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'consent_code' => fake()->unique()->regexify('TEST_[A-Z]{12}'),
            'consent_type' => 'GENERAL',
            'is_active' => false,
        ];
    }
}
