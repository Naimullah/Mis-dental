<?php

namespace Database\Factories\Patients;

use App\Enums\PatientContactRelationship;
use App\Enums\PatientContactType;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientContact;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PatientContact> */
class PatientContactFactory extends Factory
{
    /** Synthetic values only; `.invalid` can never be delivered to and the number is a reserved test range. */
    public function definition(): array
    {
        $n = fake()->unique()->numberBetween(1, 999999);

        return [
            'contact_name' => 'Synthetic Contact '.$n,
            'relationship' => PatientContactRelationship::OtherRelative,
            'contact_type' => PatientContactType::Relative,
            'phone_e164' => '+1555'.str_pad((string) $n, 7, '0', STR_PAD_LEFT),
            'email' => null,
        ];
    }

    public function forPatient(Patient $patient): static
    {
        return $this->state([
            'clinic_id' => $patient->getAttribute('clinic_id'),
            'patient_id' => $patient->getKey(),
        ]);
    }
}
