<?php

namespace Database\Factories\Finance;

use App\Models\Finance\Payroll;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Payroll> */
class PayrollFactory extends Factory
{
    protected $model = Payroll::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'clinic_id' => 1,
            'period_id' => 1,
            'employee_id' => 1,
            'currency_code' => 'AFN',
            'status' => 'draft',
            'gross_snapshot' => '1000.0000',
            'deduction_snapshot' => '0.0000',
            'net_snapshot' => '1000.0000',
            'prepared_by' => 1,
        ];
    }
}
