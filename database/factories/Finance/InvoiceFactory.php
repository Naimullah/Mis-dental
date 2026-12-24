<?php

namespace Database\Factories\Finance;

use App\Models\Finance\Invoice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic draft invoices only, with zero totals. Identity is guarded, so pass `clinic_id`, `branch_id`,
 * `legal_entity_id`, `patient_id` and `created_by` through `state`; they must exist and belong to one clinic.
 *
 * @extends Factory<Invoice>
 */
class InvoiceFactory extends Factory
{
    public function definition(): array
    {
        return [
            'currency_code' => 'AFN',
            'status' => 'draft',
            'notes' => null,
            'created_at' => '2026-12-20 04:00:00',
            'updated_at' => '2026-12-20 04:00:00',
        ];
    }
}
