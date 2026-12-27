<?php

namespace Database\Factories\Finance;

use App\Models\Finance\Expense;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Expense> */
final class ExpenseFactory extends Factory
{
    protected $model = Expense::class;

    public function definition(): array
    {
        return [
            'clinic_id' => 1, 'branch_id' => 1, 'category_id' => 1, 'created_by' => 1,
            'expense_no' => $this->faker->unique()->bothify('EXP-########'),
            'expense_date' => today()->toDateString(), 'created_at' => now()->utc(),
            'currency_code' => 'AFN', 'amount' => '1000.0000',
            'title' => $this->faker->words(3, true),
        ];
    }
}
