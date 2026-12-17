<?php

namespace App\Services\Clinics;

use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Employees\Employee;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** T05.03 list, hire, change and terminate employees. The clinic row is locked for writes. */
class Employees
{
    public function __construct(private readonly AuditTrail $audit) {}

    public function filters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(Employee::STATUSES)],
            'type' => ['nullable', Rule::in(Employee::TYPES)],
            'department' => ['nullable', 'integer'],
            'sort' => ['sometimes', Rule::in(['employee_no', 'last_name', 'hire_date', 'status'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['q' => null, 'status' => null, 'type' => null, 'department' => null, 'sort' => 'employee_no', 'direction' => 'asc'];
    }

    /** One clinic's employees, or every clinic's when none is given. */
    public function paginate(?Clinic $clinic, array $filters): LengthAwarePaginator
    {
        $query = Employee::query()
            ->join('clinics', 'clinics.id', '=', 'employees.clinic_id')
            ->join('departments', 'departments.id', '=', 'employees.department_id')
            ->join('positions', 'positions.id', '=', 'employees.position_id')
            ->select('employees.id', 'employees.clinic_id', 'employee_no', 'user_id', 'employees.department_id', 'position_id',
                'first_name', 'last_name', 'hire_date', 'employment_type', 'employees.status',
                'clinics.name as clinic_name', 'departments.name as department_name', 'positions.title as position_title')
            ->when($clinic !== null, fn ($query) => $query->where('employees.clinic_id', $clinic->id));

        if (filled($filters['q'])) {
            $term = '%'.strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match
                ->whereRaw("LOWER(employee_no) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(first_name) LIKE LOWER(?) ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(last_name) LIKE LOWER(?) ESCAPE '!'", [$term]));
        }
        foreach (['status' => 'employees.status', 'type' => 'employment_type', 'department' => 'employees.department_id'] as $filter => $column) {
            if ($filters[$filter] !== null) {
                $query->where($column, $filters[$filter]);
            }
        }

        return $query->orderBy('employees.'.$filters['sort'], $filters['direction'])->orderBy('employees.id', $filters['direction'])
            ->paginate(20)->withQueryString();
    }

    /** @param array<string, mixed> $input validated by SaveEmployeeRequest */
    public function save(User $actor, Clinic $clinic, ?int $id, array $input): Employee
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_EMPLOYEES);

        return DB::transaction(function () use ($actor, $clinic, $id, $input): Employee {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            if ($clinic->status === ClinicStatus::Closed) {
                throw ValidationException::withMessages(['employee_no' => __('A closed clinic cannot be changed.')]);
            }

            if ($id === null) {
                $employee = new Employee;
                $employee->clinic_id = $clinic->id;
                $employee->employee_no = $input['employee_no'];
                if (Employee::query()->where('clinic_id', $clinic->id)->where('employee_no', $employee->employee_no)->exists()) {
                    throw ValidationException::withMessages(['employee_no' => __('This clinic already has that employee number.')]);
                }
            } else {
                $employee = Employee::query()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($id);
                if ($employee->status === 'terminated') {
                    throw ValidationException::withMessages(['status' => __('A terminated employee record cannot be changed.')]);
                }
            }

            $employee->fill(array_intersect_key($input, array_flip($employee->getFillable())));
            if ($employee->exists && ! $employee->isDirty()) {
                return $employee;
            }
            $this->ensureValid($clinic, $employee);

            $event = match (true) {
                ! $employee->exists => 'hired',
                $employee->isDirty('status') && $employee->status === 'terminated' => 'terminated',
                default => 'updated',
            };
            if (! $employee->save()) {
                throw new RuntimeException('The employee write was cancelled.');
            }
            $this->audit->record('clinic.employee_'.$event, 'employee', $employee->id, $actor, clinicId: $clinic->id);

            return $employee;
        });
    }

    private function ensureValid(Clinic $clinic, Employee $employee): void
    {
        // A newly chosen department or position must be active; an unchanged one may have been retired since.
        if (! $employee->exists || $employee->isDirty(['department_id', 'position_id'])) {
            $position = DB::table('positions')
                ->join('departments', 'departments.id', '=', 'positions.department_id')
                ->where('positions.clinic_id', $clinic->id)
                ->where('positions.id', $employee->position_id)
                ->where('positions.department_id', $employee->department_id)
                ->where('positions.is_active', true)->where('departments.is_active', true)
                ->exists();
            if (! $position) {
                throw ValidationException::withMessages(['position_id' => __('Choose an active position of the selected department.')]);
            }
        }

        if ($employee->user_id !== null && (! $employee->exists || $employee->isDirty('user_id'))) {
            $user = User::query()->lockForUpdate()->find($employee->user_id);
            $elsewhere = DB::table('user_branch_memberships')->where('user_id', $employee->user_id)->where('clinic_id', '<>', $clinic->id)->exists();
            $linked = Employee::query()->where('user_id', $employee->user_id)->when($employee->exists, fn ($q) => $q->where('id', '<>', $employee->id))->exists();
            if ($user === null || $user->scope !== 'clinic' || $elsewhere || $linked) {
                throw ValidationException::withMessages(['user_id' => __('Choose a clinic user who is not linked elsewhere.')]);
            }
        }

        if ($employee->exists && $employee->isDirty('status') && $employee->status === 'terminated'
            && DB::table('employee_branch_assignments')->where('employee_id', $employee->id)->where('status', 'active')->exists()) {
            throw ValidationException::withMessages(['status' => __('End or cancel this employee\'s branch assignments first.')]);
        }
    }
}
