<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\SupplierInvoice;
use App\Models\Inventory\SupplierPayment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<SupplierPayment> */
final class SupplierPaymentFactory extends Factory
{
    protected $model = SupplierPayment::class;

    public function definition(): array
    {
        return ['payment_no' => 'SP-'.Str::ulid(), 'amount' => '1.0000', 'paid_at' => now()->utc(), 'idempotency_key' => (string) Str::uuid()];
    }

    public function forInvoice(SupplierInvoice $invoice, int $account): self
    {
        return $this->state(['clinic_id' => $invoice->clinic_id, 'supplier_invoice_id' => $invoice->id,
            'currency_code' => $invoice->currency_code, 'financial_account_id' => $account]);
    }
}
