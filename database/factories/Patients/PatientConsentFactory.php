<?php

namespace Database\Factories\Patients;

use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientConsent;
use App\Models\Users\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PatientConsent> */
class PatientConsentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'consent_status' => 'draft',
            'lawful_basis' => 'consent',
            'signer_name' => 'Synthetic Signer',
            'signer_relationship' => 'self',
            'is_guardian' => false,
        ];
    }

    public function forCapture(Patient $patient, ConsentTemplateVersion $version, User $actor): static
    {
        return $this->state([
            'clinic_id' => $patient->getAttribute('clinic_id'),
            'patient_id' => $patient->getKey(),
            'template_version_id' => $version->getKey(),
            'captured_by' => $actor->getKey(),
        ]);
    }
}
