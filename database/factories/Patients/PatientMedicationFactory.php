<?php

namespace Database\Factories\Patients;

use App\Enums\PatientMedicationStatus;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientMedication;
use App\Models\Users\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PatientMedication> */
class PatientMedicationFactory extends Factory
{
    /** Synthetic placeholders only; no real drug names, doses or schedules. */
    public function definition(): array
    {
        $n = fake()->unique()->numberBetween(1, 999999);

        return [
            'medication_name' => 'Synthetic medication '.$n,
            'dose_text' => 'Synthetic dose '.$n,
            'frequency_text' => 'Synthetic schedule '.$n,
            'started_on' => '2026-01-05',
            'status' => PatientMedicationStatus::Active,
            'recorded_by' => User::factory(),
        ];
    }

    public function forPatient(Patient $patient, ?User $recorder = null): static
    {
        return $this->state(fn () => [
            'clinic_id' => $patient->getAttribute('clinic_id'),
            'patient_id' => $patient->getKey(),
            ...($recorder === null ? [] : ['recorded_by' => $recorder->getKey()]),
        ]);
    }

    public function stopped(string $endedOn = '2026-02-10'): static
    {
        return $this->state(['status' => PatientMedicationStatus::Stopped, 'ended_on' => $endedOn]);
    }
}
