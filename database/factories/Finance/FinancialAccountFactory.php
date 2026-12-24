<?php

namespace Database\Factories\Finance;

use App\Models\Finance\FinancialAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic financial accounts only, with a plainly fictional identifier. Identity is guarded, so pass `clinic_id`,
 * `legal_entity_id`, `created_by` (and optionally `branch_id`) through `state`; the clinic's legal entity and branch
 * must exist and agree. The identifier is encrypted by the model cast.
 *
 * @extends Factory<FinancialAccount>
 */
class FinancialAccountFactory extends Factory
{
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->regexify('FA-[A-Z0-9]{8}'),
            'account_name' => 'Synthetic account '.fake()->unique()->numerify('####'),
            'account_type' => 'cash',
            'currency_code' => 'AFN',
            'account_identifier_encrypted' => 'SYNTHETIC-'.fake()->unique()->numerify('########'),
            'is_default' => false,
            'allow_negative' => false,
            'is_active' => true,
            'created_at' => '2026-12-19 04:00:00',
            'updated_at' => '2026-12-19 04:00:00',
        ];
    }
}
