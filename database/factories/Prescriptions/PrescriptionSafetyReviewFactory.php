<?php

namespace Database\Factories\Prescriptions;

use App\Models\Prescriptions\Prescription;
use App\Models\Prescriptions\PrescriptionSafetyReview;
use App\Services\Prescriptions\PrescriptionSafety;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PrescriptionSafetyReview> */
final class PrescriptionSafetyReviewFactory extends Factory
{
    public function definition(): array
    {
        return [
            'warning_type' => 'other', 'review_status' => 'pending',
            'finding_text' => 'Synthetic warning for manual review.',
        ];
    }

    public function forPrescription(Prescription $row): static
    {
        return $this->state(['clinic_id' => $row->clinic_id, 'prescription_id' => $row->id,
            'context_fingerprint' => app(PrescriptionSafety::class)->snapshot($row)['fingerprint']]);
    }
}
