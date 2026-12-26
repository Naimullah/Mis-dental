<?php

namespace Database\Factories\Finance;

use App\Models\Finance\RecurringExpense;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<RecurringExpense> */
class RecurringExpenseFactory extends Factory
{
    protected $model = RecurringExpense::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'clinic_id' => 1,
            'branch_id' => null,
            'category_id' => 1,
            'title' => $this->faker->unique()->words(3, true),
            'expected_amount' => '1000.0000',
            'currency_code' => 'AFN',
            'frequency' => 'monthly',
            'starts_on' => '2026-01-01',
            'next_due_on' => '2026-02-01',
            'is_active' => true,
        ];
    }
}
