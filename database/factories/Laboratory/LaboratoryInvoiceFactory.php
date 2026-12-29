<?php

namespace Database\Factories\Laboratory;

use App\Models\Laboratory\LaboratoryInvoice;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LaboratoryInvoice> */
final class LaboratoryInvoiceFactory extends Factory
{
    protected $model = LaboratoryInvoice::class;

    /**
     * Synthetic drafts only. Pass clinic_id, a laboratory_id of that clinic and created_by; the currency must exist.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['invoice_no' => 'TEST-'.fake()->unique()->numerify('######'), 'issued_on' => '2026-01-15',
            'currency_code' => 'AFN', 'total_amount' => '1000', 'created_at' => '2026-01-15 08:00:00'];
    }
}
