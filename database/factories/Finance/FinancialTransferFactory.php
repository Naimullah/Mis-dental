<?php

namespace Database\Factories\Finance;

use App\Models\Finance\FinancialTransfer;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<FinancialTransfer> */
class FinancialTransferFactory extends Factory
{
    protected $model = FinancialTransfer::class;

    /**
     * The two accounts must be given: the database checks them against the clinic and currencies.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'clinic_id' => 1,
            'transfer_no' => 'TR-'.fake()->unique()->numerify('9#####'),
            'from_amount' => '100.0000',
            'from_currency_code' => 'AFN',
            'to_amount' => '100.0000',
            'to_currency_code' => 'AFN',
            'exchange_rate_snapshot' => '1',
            'transferred_at' => '2026-01-28 00:00:00',
            'idempotency_key' => (string) Str::uuid(),
        ];
    }
}
