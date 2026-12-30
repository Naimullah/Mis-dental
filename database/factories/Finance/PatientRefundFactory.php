<?php

namespace Database\Factories\Finance;

use App\Models\Finance\PatientRefund;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<PatientRefund> */
class PatientRefundFactory extends Factory
{
    protected $model = PatientRefund::class;

    // Supply the clinic, patient, payment, account, currency and requester of a posted payment from the fixture.
    public function definition(): array
    {
        $now = now()->utc()->format('Y-m-d H:i:s');

        return ['refund_no' => 'RF-'.fake()->unique()->numerify('######'), 'amount' => '1.0000', 'currency_code' => 'AFN',
            'reason' => 'Overpayment', 'status' => 'requested', 'idempotency_key' => (string) Str::uuid(),
            'created_at' => $now, 'updated_at' => $now];
    }
}
