<?php

namespace Database\Factories\Employees;

use App\Models\Employees\EmployeeSalaryStructure;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EmployeeSalaryStructure> */
final class EmployeeSalaryStructureFactory extends Factory
{
    protected $model = EmployeeSalaryStructure::class;

    /**
     * Supply the matching clinic_id and employee_id.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'base_salary' => '25000.0000',
            'fixed_allowance' => '1500.0000',
            'currency_code' => 'AFN',
            'effective_from' => '2026-01-01',
            'effective_to' => null,
            'approved_by' => null,
        ];
    }
}
