<?php

namespace Database\Factories\Finance;

use App\Models\Finance\DoctorCompensationContract;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DoctorCompensationContract> */
class DoctorCompensationContractFactory extends Factory
{
    protected $model = DoctorCompensationContract::class;

    public function definition(): array
    {
        return ['compensation_type' => 'salary', 'base_salary' => '1000.0000', 'currency_code' => 'AFN',
            'effective_from' => '2030-01-01', 'status' => 'draft'];
    }
}
