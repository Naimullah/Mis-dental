<?php

namespace Database\Factories\ClinicServices;

use App\Models\ClinicServices\ClinicServicePrice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * The parent and currency must already exist: pass `clinic_id`, `clinic_service_id` and `currency_code`.
 *
 * @extends Factory<ClinicServicePrice>
 */
class ClinicServicePriceFactory extends Factory
{
    protected $model = ClinicServicePrice::class;

    public function definition(): array
    {
        return [
            'unit_price' => '100',
            'effective_from' => now()->utc()->addMonth()->toDateString(),
            'effective_to' => null,
        ];
    }
}
