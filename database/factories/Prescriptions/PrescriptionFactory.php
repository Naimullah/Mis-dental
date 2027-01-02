<?php

namespace Database\Factories\Prescriptions;

use App\Models\Prescriptions\Prescription;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Prescription> */
final class PrescriptionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'prescription_no' => fake()->unique()->numerify('DEMO-########'),
            'status' => 'draft', 'prescribed_at' => now()->utc()->toDateTimeString(),
        ];
    }

    public function forPatient(int $clinic, int $branch, int $patient, int $dentist): static
    {
        return $this->state(['clinic_id' => $clinic, 'branch_id' => $branch, 'patient_id' => $patient, 'dentist_id' => $dentist]);
    }
}
