<?php

namespace Database\Factories\ClinicServices;

use App\Models\ClinicServices\ClinicService;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * The clinic must already exist, so pass `clinic_id` when creating.
 *
 * @extends Factory<ClinicService>
 */
class ClinicServiceFactory extends Factory
{
    protected $model = ClinicService::class;

    public function definition(): array
    {
        return [
            'service_id' => null,
            'code' => 'CS-'.fake()->unique()->numerify('######'),
            'display_name' => ucfirst(fake()->words(3, true)),
        ];
    }
}
