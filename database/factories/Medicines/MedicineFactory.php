<?php

namespace Database\Factories\Medicines;

use App\Models\Medicines\Medicine;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Medicine> */
final class MedicineFactory extends Factory
{
    public function definition(): array
    {
        $suffix = fake()->unique()->numerify('######');

        return ['code' => 'TEST-'.$suffix, 'generic_name' => 'Synthetic medicine '.$suffix, 'is_active' => true];
    }
}
