<?php

namespace Database\Factories\Laboratory;

use App\Models\Laboratory\LaboratoryService;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LaboratoryService> */
final class LaboratoryServiceFactory extends Factory
{
    protected $model = LaboratoryService::class;

    /**
     * Pass clinic_id and a laboratory_id of that clinic; the currency must already exist.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->numerify('LS-######'),
            'name' => 'Synthetic laboratory service '.fake()->unique()->numerify('#####'),
            'default_price' => '100',
            'currency_code' => 'AFN',
        ];
    }
}
