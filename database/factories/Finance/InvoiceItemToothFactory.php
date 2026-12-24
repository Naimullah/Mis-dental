<?php

namespace Database\Factories\Finance;

use App\Models\Finance\InvoiceItemTooth;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic invoice line tooth links only. Identity is guarded, so pass `clinic_id`, `invoice_item_id`, `tooth_id` and
 * `created_by` through `state`. The line must be a manual line of a draft invoice.
 *
 * @extends Factory<InvoiceItemTooth>
 */
class InvoiceItemToothFactory extends Factory
{
    public function definition(): array
    {
        return ['created_at' => '2026-12-19 04:00:00'];
    }
}
