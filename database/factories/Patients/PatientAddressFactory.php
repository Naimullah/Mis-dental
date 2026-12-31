<?php

namespace Database\Factories\Patients;

use App\Models\Patients\Patient;
use App\Models\Patients\PatientAddress;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PatientAddress> */
class PatientAddressFactory extends Factory
{
    /** Synthetic values only. Give the patient and the area: forPatient() and inArea(). */
    public function definition(): array
    {
        return [
            'address_type' => 'current',
            'city_or_locality' => 'Sample City',
            'street_address' => 'Synthetic Street '.fake()->unique()->numberBetween(1, 999999),
            'valid_from' => now()->utc(),
            'created_at' => now()->utc(),
        ];
    }

    public function forPatient(Patient $patient): static
    {
        return $this->state(['clinic_id' => $patient->getAttribute('clinic_id'), 'patient_id' => $patient->getKey()]);
    }

    public function inArea(int $areaId, string $countryCode): static
    {
        return $this->state(['administrative_area_id' => $areaId, 'country_code' => $countryCode]);
    }
}
