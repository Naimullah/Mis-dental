<?php

namespace Database\Factories\ClinicServices;

use App\Models\ClinicServices\BranchServicePrice;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BranchServicePrice> */
class BranchServicePriceFactory extends Factory
{
    protected $model = BranchServicePrice::class;

    public function definition(): array
    {
        return ['currency_code' => 'AFN', 'unit_price' => '100.0000', 'effective_from' => '2030-01-01', 'is_active' => true];
    }
}
