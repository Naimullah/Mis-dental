<?php

namespace Database\Factories\Finance;

use App\Models\Finance\ExpensePayment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<ExpensePayment> */
class ExpensePaymentFactory extends Factory
{
    protected $model = ExpensePayment::class;

    /**
     * The expense, account and amount must be given: the database checks that they agree.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'clinic_id' => 1,
            'currency_code' => 'AFN',
            'paid_at' => '2026-01-28 00:00:00',
            'idempotency_key' => (string) Str::uuid(),
        ];
    }
}
