<?php

namespace Database\Factories\Finance;

use App\Models\Finance\PatientPayment;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PatientPayment> */
class PatientPaymentFactory extends Factory
{
    protected $model = PatientPayment::class;

    // Supply tenant, patient, branch, method and account from a matching fixture.
    public function definition(): array
    {
        return ['receipt_no' => 'RCT-'.fake()->uuid(), 'amount' => '10.00', 'currency_code' => 'AFN', 'paid_at' => now()->utc(), 'status' => 'pending', 'idempotency_key' => fake()->uuid()];
    }
}
