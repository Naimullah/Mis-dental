<?php

namespace Database\Factories\Services;

use App\Models\Services\ServiceCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ServiceCategory> */
class ServiceCategoryFactory extends Factory
{
    protected $model = ServiceCategory::class;

    public function definition(): array
    {
        return [
            'code' => 'CAT-'.fake()->unique()->numerify('######'),
            'name' => ucfirst(fake()->words(2, true)),
        ];
    }
}
