<?php

namespace Database\Factories\Finance;

use App\Models\Finance\ExpenseCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data only. Give clinic_id.
 *
 * @extends Factory<ExpenseCategory>
 */
class ExpenseCategoryFactory extends Factory
{
    protected $model = ExpenseCategory::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['code' => 'CAT_'.$this->faker->unique()->numberBetween(1, 999999), 'name' => 'Test category'];
    }
}
