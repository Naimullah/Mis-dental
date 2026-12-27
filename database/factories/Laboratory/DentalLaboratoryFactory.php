<?php

namespace Database\Factories\Laboratory;

use App\Models\Laboratory\DentalLaboratory;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DentalLaboratory> */
final class DentalLaboratoryFactory extends Factory
{
    protected $model = DentalLaboratory::class;

    /**
     * The clinic and country must already exist.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->numerify('LAB-######'),
            'name' => 'Synthetic laboratory '.fake()->unique()->numerify('#####'),
            'country_code' => 'AF',
            'created_at' => '2026-01-01 00:00:00',
        ];
    }
}
