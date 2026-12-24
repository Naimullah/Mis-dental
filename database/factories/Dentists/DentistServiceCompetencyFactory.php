<?php

namespace Database\Factories\Dentists;

use App\Models\Dentists\DentistServiceCompetency;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data only. Give clinic_id, dentist_id and clinic_service_id of the same clinic.
 *
 * @extends Factory<DentistServiceCompetency>
 */
class DentistServiceCompetencyFactory extends Factory
{
    protected $model = DentistServiceCompetency::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['is_active' => true];
    }
}
