<?php

namespace Database\Factories\Finance;

use App\Models\Finance\AccountingPeriod;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AccountingPeriod> */
class AccountingPeriodFactory extends Factory
{
    protected $model = AccountingPeriod::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'clinic_id' => 1,
            'legal_entity_id' => 1,
            'starts_on' => now()->startOfYear()->toDateString(),
            'ends_on' => now()->endOfYear()->toDateString(),
            'status' => 'open',
        ];
    }
}
