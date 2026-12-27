<?php

namespace Database\Factories\Finance;

use App\Models\Finance\PayrollPayment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<PayrollPayment> */
class PayrollPaymentFactory extends Factory
{
    protected $model = PayrollPayment::class;

    /**
     * The payroll, account, amount and currency must be given: the database checks that they agree.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'clinic_id' => 1,
            'payment_no' => 'PP-'.$this->faker->unique()->numerify('######'),
            'currency_code' => 'AFN',
            'paid_at' => '2026-01-28 00:00:00',
            'idempotency_key' => (string) Str::uuid(),
        ];
    }
}
