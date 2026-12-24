<?php

namespace Database\Factories\Employees;

use App\Enums\EmployeeAssignmentStatus;
use App\Models\Employees\EmployeeBranchAssignment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data only: writes the row directly, without the service checks or audit record. Give clinic_id,
 * employee_id, branch_id and position_id of the same clinic.
 *
 * @extends Factory<EmployeeBranchAssignment>
 */
class EmployeeBranchAssignmentFactory extends Factory
{
    protected $model = EmployeeBranchAssignment::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['starts_on' => '2030-01-01', 'ends_on' => null, 'is_primary' => false, 'status' => EmployeeAssignmentStatus::Active];
    }
}
