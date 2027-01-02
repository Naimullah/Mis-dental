<?php

namespace Database\Factories\Ingredients;

use App\Models\Ingredients\Ingredient;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Ingredient> */
final class IngredientFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => 'Synthetic ingredient '.fake()->unique()->numerify('######')];
    }
}
