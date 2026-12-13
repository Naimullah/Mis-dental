<?php

namespace Database\Factories;

use App\Enums\PatientCommunicationType;
use App\Models\Patient;
use App\Models\PatientCommunicationMethod;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PatientCommunicationMethod> */
class PatientCommunicationMethodFactory extends Factory
{
    /** Synthetic values only; `.invalid` can never be delivered to. */
    public function definition(): array
    {
        $address = 'synthetic-'.fake()->unique()->numberBetween(1, 999999).'@example.invalid';

        return [
            'method_type' => PatientCommunicationType::Email,
            'value' => $address,
            'normalized_value' => $address,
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
