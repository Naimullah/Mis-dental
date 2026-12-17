<?php

namespace Database\Factories\Patients;

use App\Enums\PatientAllergySeverity;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientAllergy;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PatientAllergy> */
class PatientAllergyFactory extends Factory
{
    /** Synthetic labels only; no real clinical data. */
    public function definition(): array
    {
        $n = fake()->unique()->numberBetween(1, 999999);

        return [
            'substance_name' => 'Synthetic substance '.$n,
            'reaction' => 'Synthetic reaction '.$n,
            'severity' => PatientAllergySeverity::Mild,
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
