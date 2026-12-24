<?php

namespace Database\Factories\Finance;

use App\Models\Finance\AccountBalance;
use App\Models\Finance\FinancialAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AccountBalance> */
final class AccountBalanceFactory extends Factory
{
    // Use make() for an expected snapshot. Only the balance service persists rows.
    public function definition(): array
    {
        return ['balance' => '0.0000', 'updated_at' => now()->utc()];
    }

    public function forAccount(FinancialAccount $account): static
    {
        return $this->state(['clinic_id' => $account->clinic_id, 'financial_account_id' => $account->id]);
    }
}
