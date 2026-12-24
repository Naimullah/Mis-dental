<?php

namespace App\Models\Employees;

use Illuminate\Database\Eloquent\Model;

/**
 * T05.03 an employee or contracted professional. Written only through Employees; never deleted.
 *
 * @property int $id
 * @property int $clinic_id
 * @property string $status
 */
class Employee extends Model
{
    public const TYPES = ['permanent', 'fixed_term', 'contract', 'visiting'];

    public const STATUSES = ['active', 'on_leave', 'suspended', 'terminated'];

    protected $fillable = ['user_id', 'department_id', 'position_id', 'first_name', 'last_name', 'hire_date', 'employment_type', 'status'];

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'department_id' => 'integer', 'position_id' => 'integer'];
    }
}
