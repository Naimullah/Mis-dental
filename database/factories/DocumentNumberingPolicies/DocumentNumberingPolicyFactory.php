<?php

namespace Database\Factories\DocumentNumberingPolicies;

use App\Models\DocumentNumberingPolicies\DocumentNumberingPolicy;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic policies only. Needs an existing clinic (and branch for an override): pass `clinic_id`, `branch_id` and
 * `document_type`, or use `forClinic`. Clinic, branch, type and the active flag are guarded, so set them with `state`.
 *
 * @extends Factory<DocumentNumberingPolicy>
 */
class DocumentNumberingPolicyFactory extends Factory
{
    public function definition(): array
    {
        return [
            'document_type' => 'invoice',
            'prefix' => 'INV',
            'include_year' => true,
            'number_width' => 6,
            'reset_period' => 'yearly',
            'is_active' => false,
            'branch_id' => null,
        ];
    }

    public function forClinic(int $clinicId, ?int $branchId = null): static
    {
        return $this->state(['clinic_id' => $clinicId, 'branch_id' => $branchId]);
    }

    public function ofType(string $type, string $prefix): static
    {
        return $this->state(['document_type' => $type, 'prefix' => $prefix]);
    }

    public function active(): static
    {
        return $this->state(['is_active' => true]);
    }
}
