<?php

namespace Database\Factories\Patients;

use App\Models\IdentityDocumentTypes\IdentityDocumentType;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientIdentityDocument;
use App\Services\Patients\PatientDocumentNumber;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PatientIdentityDocument> */
final class PatientIdentityDocumentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'issued_on' => now()->utc()->subYear()->toDateString(),
            'is_primary' => false,
            'created_at' => now()->utc(),
        ];
    }

    /** Supply an existing patient and type to keep both composite keys valid. */
    public function forPatient(Patient $patient, IdentityDocumentType $type): static
    {
        $clinic = $patient->getAttribute('clinic_id');

        return $this->state(fn () => [
            'clinic_id' => $clinic,
            'patient_id' => $patient->getKey(),
            'document_type_id' => $type->getKey(),
            'issuing_country_code' => $type->country_code,
        ] + PatientDocumentNumber::protect($clinic, $type->getKey(), 'DEMO-'.fake()->uuid()));
    }
}
