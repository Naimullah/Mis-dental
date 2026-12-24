<?php

namespace Database\Factories\Finance;

use App\Models\Finance\InvoiceItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Synthetic manual lines: 1 x 100, no tax. Pass `clinic_id`, `invoice_id` and `created_by` through `state`; the invoice
 * must be a draft of that clinic.
 *
 * @extends Factory<InvoiceItem>
 */
class InvoiceItemFactory extends Factory
{
    public function definition(): array
    {
        return [
            'procedure_id' => null,
            'description_snapshot' => 'Demo line',
            'quantity' => 1,
            'unit_price_snapshot' => 100,
            'line_discount_snapshot' => 0,
            'tax_code_id' => null,
            'tax_amount_snapshot' => 0,
            'line_total_snapshot' => 100,
            'created_at' => '2026-12-20 04:00:00',
            'updated_at' => '2026-12-20 04:00:00',
        ];
    }
}
