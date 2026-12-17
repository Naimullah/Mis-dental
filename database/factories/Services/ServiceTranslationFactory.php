<?php

namespace Database\Factories\Services;

use App\Models\Services\Service;
use App\Models\Services\ServiceTranslation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * The language must already exist, so pass `locale_code` when creating.
 *
 * @extends Factory<ServiceTranslation>
 */
class ServiceTranslationFactory extends Factory
{
    protected $model = ServiceTranslation::class;

    public function definition(): array
    {
        return [
            'service_id' => Service::factory(),
            'display_name' => ucfirst(fake()->words(3, true)),
            'description' => null,
        ];
    }
}
