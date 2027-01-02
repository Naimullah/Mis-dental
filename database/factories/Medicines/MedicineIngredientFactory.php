<?php

namespace Database\Factories\Medicines;

use App\Models\Ingredients\Ingredient;
use App\Models\Medicines\Medicine;
use App\Models\Medicines\MedicineIngredient;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MedicineIngredient> */
final class MedicineIngredientFactory extends Factory
{
    protected $model = MedicineIngredient::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'medicine_id' => Medicine::factory()->state(['is_active' => true]),
            'ingredient_id' => Ingredient::factory(),
        ];
    }
}
