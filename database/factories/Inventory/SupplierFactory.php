<?php

namespace Database\Factories\Inventory;

use App\Models\Inventory\Supplier;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Supplier> */
final class SupplierFactory extends Factory
{
    protected $model = Supplier::class;

    public function definition(): array
    {
        return [
            'supplier_code' => fake()->unique()->numerify('SUP-######'),
            'legal_name' => fake()->company(),
            'contact_name' => fake()->name(),
            'country_code' => 'AF',
        ];
    }
}
