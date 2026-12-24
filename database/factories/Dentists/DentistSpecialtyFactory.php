<?php

namespace Database\Factories\Dentists;

use App\Models\Dentists\DentistSpecialty;
use App\Models\Specialties\Specialty;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data only. Give clinic_id and dentist_id of the same clinic.
 *
 * @extends Factory<DentistSpecialty>
 */
class DentistSpecialtyFactory extends Factory
{
    protected $model = DentistSpecialty::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['specialty_id' => Specialty::factory(), 'deleted_at' => null];
    }
}
