<?php

namespace Database\Factories\CrossBorderAccess;

use App\Models\CrossBorderAccess\CrossBorderAccessApproval;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic pending requests only; a request is never born decided. Pass `clinic_id` and `requested_by` through
 * `state`. The countries AF and PK must exist.
 *
 * @extends Factory<CrossBorderAccessApproval>
 */
final class CrossBorderAccessApprovalFactory extends Factory
{
    public function definition(): array
    {
        return [
            'source_country_code' => 'AF',
            'destination_country_code' => 'PK',
            'purpose' => 'Synthetic care coordination',
            'legal_basis_ref' => 'DEMO-POLICY',
            'approval_status' => 'pending',
            'valid_from' => now()->utc()->addDay()->startOfMinute(),
            'valid_to' => now()->utc()->addMonth()->startOfMinute(),
        ];
    }
}
