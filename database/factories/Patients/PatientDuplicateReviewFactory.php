<?php

namespace Database\Factories\Patients;

use App\Models\Patients\Patient;
use App\Models\Patients\PatientDuplicateReview;
use Illuminate\Database\Eloquent\Factories\Factory;
use InvalidArgumentException;

/** @extends Factory<PatientDuplicateReview> */
final class PatientDuplicateReviewFactory extends Factory
{
    public function definition(): array
    {
        return ['result' => null, 'reviewed_at' => null, 'reviewed_by' => null, 'notes' => null];
    }

    public function forPair(Patient $candidate, Patient $match): static
    {
        $clinic = $candidate->getAttribute('clinic_id');
        if (! $candidate->exists || ! $match->exists || $clinic !== $match->getAttribute('clinic_id') || $candidate->is($match)) {
            throw new InvalidArgumentException('Select two different patients in the same clinic.');
        }

        return $this->state([
            'clinic_id' => $clinic,
            'candidate_patient_id' => $candidate->getKey(),
            'matched_patient_id' => $match->getKey(),
        ]);
    }
}
