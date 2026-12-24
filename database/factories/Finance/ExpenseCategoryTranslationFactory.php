<?php

namespace Database\Factories\Finance;

use App\Models\Finance\ExpenseCategoryTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data only. Give clinic_id and category_id of one clinic.
 *
 * @extends Factory<ExpenseCategoryTranslation>
 */
class ExpenseCategoryTranslationFactory extends Factory
{
    protected $model = ExpenseCategoryTranslation::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['locale_code' => 'fa-AF', 'display_name' => 'کتگوری آزمایشی'];
    }
}
