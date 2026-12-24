<?php

namespace App\Models\Employees;

use Database\Factories\Employees\EmployeeSalaryStructureFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int $clinic_id
 * @property int $employee_id
 * @property string $currency_code
 * @property string $base_salary
 * @property string $fixed_allowance
 * @property string $effective_from
 * @property string|null $effective_to
 * @property int|null $approved_by
 */
final class EmployeeSalaryStructure extends Model
{
    /** @use HasFactory<EmployeeSalaryStructureFactory> */
    use HasFactory, SoftDeletes;

    public $timestamps = false;

    protected $hidden = ['base_salary', 'fixed_allowance'];

    protected function casts(): array
    {
        return ['base_salary' => 'decimal:4', 'fixed_allowance' => 'decimal:4'];
    }

    public function revision(): string
    {
        return hash_hmac('sha256', serialize($this->only([
            'id', 'clinic_id', 'employee_id', 'currency_code', 'base_salary', 'fixed_allowance',
            'effective_from', 'effective_to', 'approved_by', 'deleted_at',
        ])), config('app.key'));
    }
}
