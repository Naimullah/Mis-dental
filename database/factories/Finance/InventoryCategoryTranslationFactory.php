<?php

namespace Database\Factories\Finance;

use App\Models\Finance\InventoryCategoryTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data only. Give clinic_id and category_id of one clinic.
 *
 * @extends Factory<InventoryCategoryTranslation>
 */
class InventoryCategoryTranslationFactory extends Factory
{
    protected $model = InventoryCategoryTranslation::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['locale_code' => 'fa-AF', 'display_name' => 'کتگوری آزمایشی'];
    }
}
