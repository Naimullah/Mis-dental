<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\SupplierInvoice;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SupplierInvoice> */
final class SupplierInvoiceFactory extends Factory
{
    protected $model = SupplierInvoice::class;

    /**
     * Synthetic drafts only. Pass clinic_id, a supplier_id of that clinic and created_by; the currency must exist.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['supplier_invoice_no' => 'TEST-'.fake()->unique()->numerify('######'), 'invoice_date' => '2026-01-15',
            'currency_code' => 'AFN', 'total_amount' => '1000', 'created_at' => '2026-01-15 08:00:00'];
    }
}
