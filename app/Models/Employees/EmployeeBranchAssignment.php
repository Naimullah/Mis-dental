<?php

namespace App\Models\Employees;

use App\Enums\EmployeeAssignmentStatus;
use Database\Factories\Employees\EmployeeBranchAssignmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Table 108: where an employee works. Written only through EmployeeAssignments; never deleted.
 *
 * @property int $id
 * @property int $clinic_id
 * @property int $employee_id
 * @property int $branch_id
 * @property int $position_id
 * @property string $starts_on
 * @property string|null $ends_on
 * @property bool $is_primary
 * @property EmployeeAssignmentStatus $status
 */
class EmployeeBranchAssignment extends Model
{
    /** @use HasFactory<EmployeeBranchAssignmentFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['position_id', 'ends_on', 'is_primary'];

    protected static function newFactory(): EmployeeBranchAssignmentFactory
    {
        return EmployeeBranchAssignmentFactory::new();
    }

    protected function casts(): array
    {
        return ['is_primary' => 'boolean', 'status' => EmployeeAssignmentStatus::class];
    }
}
