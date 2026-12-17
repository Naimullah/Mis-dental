<?php

namespace Database\Factories\Services;

use App\Models\Services\Service;
use App\Models\Services\ServiceCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Service> */
class ServiceFactory extends Factory
{
    protected $model = Service::class;

    public function definition(): array
    {
        return [
            'category_id' => ServiceCategory::factory(),
            'code' => 'SRV-'.fake()->unique()->numerify('######'),
            'name' => ucfirst(fake()->words(3, true)),
        ];
    }
}
