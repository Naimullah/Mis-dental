<?php

namespace Database\Factories\Laboratory;

use App\Models\Laboratory\LaboratoryInvoice;
use App\Models\Laboratory\LaboratoryPayment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<LaboratoryPayment> */
final class LaboratoryPaymentFactory extends Factory
{
    protected $model = LaboratoryPayment::class;

    public function definition(): array
    {
        return ['payment_no' => 'LP-'.Str::ulid(), 'amount' => '1.0000', 'paid_at' => now()->utc(), 'idempotency_key' => (string) Str::uuid()];
    }

    public function forInvoice(LaboratoryInvoice $invoice, int $account): self
    {
        return $this->state(['clinic_id' => $invoice->clinic_id, 'laboratory_invoice_id' => $invoice->id,
            'currency_code' => $invoice->currency_code, 'financial_account_id' => $account]);
    }
}
