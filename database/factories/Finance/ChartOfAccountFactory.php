<?php

namespace Database\Factories\Finance;

use App\Models\Finance\ChartOfAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ChartOfAccount> */
class ChartOfAccountFactory extends Factory
{
    protected $model = ChartOfAccount::class;

    public function definition(): array
    {
        return ['code' => strtoupper($this->faker->unique()->bothify('ACCT-####')), 'name' => $this->faker->words(2, true),
            'account_class' => 'asset', 'normal_balance' => 'debit', 'is_active' => true];
    }
}
