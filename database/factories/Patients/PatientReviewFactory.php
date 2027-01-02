<?php

namespace Database\Factories\Patients;

use App\Models\Patients\PatientConsent;
use App\Models\Patients\PatientReview;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PatientReview> */
final class PatientReviewFactory extends Factory
{
    public function definition(): array
    {
        return ['rating' => 4, 'review_text' => 'Synthetic review of the waiting area.'];
    }

    public function forConsent(PatientConsent $consent, int $branch): static
    {
        return $this->state(['clinic_id' => $consent->clinic_id, 'branch_id' => $branch,
            'patient_id' => $consent->patient_id, 'consent_id' => $consent->id]);
    }
}
