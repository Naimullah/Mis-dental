<?php

namespace Database\Factories\Patients;

use App\Models\Patients\PatientBranchRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic drafts only. Pass `clinic_id`, `patient_id`, `source_branch_id`, `destination_branch_id` and `requested_by`
 * through `state`.
 *
 * @extends Factory<PatientBranchRequest>
 */
final class PatientBranchRequestFactory extends Factory
{
    public function definition(): array
    {
        return [
            'request_type' => 'referral',
            'purpose' => 'consultation',
            'reason' => null,
            'status' => 'draft',
            'requested_at' => now()->utc()->startOfSecond(),
            'version' => 1,
        ];
    }
}
