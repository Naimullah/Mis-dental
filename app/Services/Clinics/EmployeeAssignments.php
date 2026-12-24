<?php

namespace App\Services\Clinics;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Enums\EmployeeAssignmentStatus;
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

/**
 * T05.07 list, create, change, end and cancel branch assignments. An assignment records where
 * someone works; branch memberships, not this, grant system access.
 */
class EmployeeAssignments
{
    public function __construct(private readonly AuditTrail $audit) {}

    /** @return array<string, mixed> */
    public function filters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(EmployeeAssignmentStatus::class)],
            'branch' => ['nullable', 'integer'],
            'sort' => ['sometimes', Rule::in(['starts_on', 'ends_on', 'status'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
        ]) + ['q' => null, 'status' => null, 'branch' => null, 'sort' => 'starts_on', 'direction' => 'desc'];
    }

    /**
     * One employee's assignments, or every assignment when none is given.
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<array-key, covariant array<array-key, mixed>>
     */
    public function paginate(?Employee $employee, array $filters): LengthAwarePaginator
    {
        $query = DB::table('employee_branch_assignments as a')
            ->join('employees as e', 'e.id', '=', 'a.employee_id')
            ->join('clinics as c', 'c.id', '=', 'a.clinic_id')
            ->join('clinic_branches as b', 'b.id', '=', 'a.branch_id')
            ->join('positions as p', 'p.id', '=', 'a.position_id')
            ->select('a.id', 'a.clinic_id', 'a.employee_id', 'a.branch_id', 'a.position_id', 'a.starts_on', 'a.ends_on', 'a.is_primary',
                'a.status', 'e.employee_no', 'e.first_name', 'e.last_name', 'c.name as clinic_name', 'b.name as branch_name',
                'p.title as position_title')
            ->when($employee !== null, fn ($query) => $query->where('a.employee_id', $employee->id));

        if (filled($filters['q'])) {
            $term = '%'.strtr(mb_strtolower($filters['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($match) => $match
                ->whereRaw("LOWER(e.employee_no) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(e.first_name) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(e.last_name) LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("LOWER(b.name) LIKE ? ESCAPE '!'", [$term]));
        }
        if ($filters['status'] !== null) {
            $query->where('a.status', $filters['status']);
        }
        if ($filters['branch'] !== null) {
            $query->where('a.branch_id', $filters['branch']);
        }

        return $query->orderBy('a.'.$filters['sort'], $filters['direction'])->orderBy('a.id', $filters['direction'])
            ->paginate(20)->withQueryString()
            ->through(function (object $record): array {
                $row = (array) $record;

                return [...$row, 'is_primary' => (bool) $row['is_primary']];
            });
    }

    /** @param array<string, mixed> $input */
    public function create(User $actor, Clinic $clinic, int $employeeId, array $input): void
    {
        $this->write($actor, $clinic, $employeeId, function (Clinic $clinic, Employee $employee) use ($actor, $input): void {
            $this->ensureChangeable($clinic, $employee, (int) $input['branch_id']);
            $row = [
                'clinic_id' => $clinic->id,
                'employee_id' => $employee->id,
                'branch_id' => (int) $input['branch_id'],
                'position_id' => (int) $input['position_id'],
                'starts_on' => $input['starts_on'],
                'ends_on' => $input['ends_on'] ?? null,
                'is_primary' => (bool) $input['is_primary'],
                'status' => EmployeeAssignmentStatus::Active->value,
            ];
            $this->ensurePosition($clinic, $row['position_id']);
            $this->ensureFits($row, null);
            $this->record('created', $actor, DB::table('employee_branch_assignments')->insertGetId($row), $clinic);
        });
    }

    /**
     * Only the position, end date and primary flag of an active assignment can change.
     *
     * @param  array<string, mixed>  $input
     */
    public function update(User $actor, Clinic $clinic, int $employeeId, int $id, array $input): void
    {
        $this->write($actor, $clinic, $employeeId, function (Clinic $clinic, Employee $employee) use ($actor, $id, $input): void {
            $current = $this->locked($employee, $id);
            $this->ensureChangeable($clinic, $employee, (int) $current['branch_id']);
            $change = [
                'position_id' => (int) $input['position_id'],
                'ends_on' => $input['ends_on'] ?? null,
                'is_primary' => (bool) $input['is_primary'],
            ];
            if ((int) $current['position_id'] !== $change['position_id']) {
                $this->ensurePosition($clinic, $change['position_id']);
            }
            $this->ensureFits([...$current, ...$change], $id);
            if ($change['ends_on'] !== null) {
                $this->ensureNoDentistWork($current, $change['ends_on']);
            }
            DB::table('employee_branch_assignments')->where('id', $id)->update($change);
            $this->record('updated', $actor, $id, $clinic);
        });
    }

    /** Ending and cancelling work even when the clinic or branch is closed: they only take work away. */
    public function end(User $actor, Clinic $clinic, int $employeeId, int $id, string $date): void
    {
        $this->write($actor, $clinic, $employeeId, function (Clinic $clinic, Employee $employee) use ($actor, $id, $date): void {
            $current = $this->locked($employee, $id);
            if ($date < $current['starts_on']) {
                throw ValidationException::withMessages(['ends_on' => __('The end must not be before the start.')]);
            }
            $this->ensureNoDentistWork($current, null);
            // Shortening is always safe; extending must still not run into another assignment.
            $this->ensureFits([...$current, 'ends_on' => $date, 'is_primary' => false], $id);
            DB::table('employee_branch_assignments')->where('id', $id)->update(['ends_on' => $date, 'status' => EmployeeAssignmentStatus::Ended->value]);
            $this->record('ended', $actor, $id, $clinic);
        });
    }

    public function cancel(User $actor, Clinic $clinic, int $employeeId, int $id): void
    {
        $this->write($actor, $clinic, $employeeId, function (Clinic $clinic, Employee $employee) use ($actor, $id): void {
            $this->ensureNoDentistWork($this->locked($employee, $id), null);
            DB::table('employee_branch_assignments')->where('id', $id)->update(['status' => EmployeeAssignmentStatus::Cancelled->value]);
            $this->record('cancelled', $actor, $id, $clinic);
        });
    }

    private function write(User $actor, Clinic $clinic, int $employeeId, callable $operation): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_EMPLOYEE_ASSIGNMENTS);

        DB::transaction(function () use ($clinic, $employeeId, $operation): void {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            $operation($clinic, Employee::query()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($employeeId));
        });
    }

    /** @return array<array-key, mixed> */
    private function locked(Employee $employee, int $id): array
    {
        $row = DB::table('employee_branch_assignments')->where('employee_id', $employee->id)->where('id', $id)->lockForUpdate()->first();
        abort_if($row === null, 404);
        if ($row->status !== EmployeeAssignmentStatus::Active->value) {
            throw ValidationException::withMessages(['status' => __('This assignment is history and cannot be changed.')]);
        }

        return (array) $row;
    }

    /**
     * With $until, only dentist work reaching past that date blocks the change; without it, any open work does.
     *
     * @param  array<array-key, mixed>  $assignment
     */
    private function ensureNoDentistWork(array $assignment, ?string $until): void
    {
        $blocked = DB::table('dentist_branch_assignments as a')
            ->join('dentists as d', 'd.id', '=', 'a.dentist_id')
            ->where('d.employee_id', $assignment['employee_id'])
            ->where('a.branch_id', $assignment['branch_id'])
            ->where('a.status', 'active')
            ->when($until !== null, fn ($query) => $query->where(fn ($late) => $late->whereNull('a.ends_on')->orWhere('a.ends_on', '>', $until)))
            ->exists();
        if ($blocked) {
            throw ValidationException::withMessages(['ends_on' => __('End the dentist assignment at this branch first.')]);
        }
    }

    private function ensureChangeable(Clinic $clinic, Employee $employee, int $branchId): void
    {
        $branch = $clinic->branches()->lockForUpdate()->find($branchId);
        if ($branch === null) {
            throw ValidationException::withMessages(['branch_id' => __('Choose a branch of this clinic.')]);
        }
        if ($clinic->status === ClinicStatus::Closed || $branch->status === BranchStatus::Closed) {
            throw ValidationException::withMessages(['branch_id' => __('A closed clinic or branch cannot be changed.')]);
        }
        if ($employee->status === 'terminated') {
            throw ValidationException::withMessages(['branch_id' => __('A terminated employee record cannot be changed.')]);
        }
    }

    private function ensurePosition(Clinic $clinic, int $positionId): void
    {
        if (! DB::table('positions')->where(['clinic_id' => $clinic->id, 'id' => $positionId, 'is_active' => true])->exists()) {
            throw ValidationException::withMessages(['position_id' => __('Choose an active position of this clinic.')]);
        }
    }

    /** @param array<string, mixed> $row */
    private function ensureFits(array $row, ?int $except): void
    {
        if ($row['ends_on'] !== null && $row['ends_on'] < $row['starts_on']) {
            throw ValidationException::withMessages(['ends_on' => __('The end must not be before the start.')]);
        }

        $others = DB::table('employee_branch_assignments')->where('employee_id', $row['employee_id'])
            ->when($except !== null, fn ($query) => $query->where('id', '<>', $except));
        $overlaps = (clone $others)->where('branch_id', $row['branch_id'])->where('status', '<>', 'cancelled')
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $row['starts_on']))
            ->when($row['ends_on'] !== null, fn ($query) => $query->where('starts_on', '<=', $row['ends_on']))
            ->exists();
        if ($overlaps) {
            throw ValidationException::withMessages(['starts_on' => __('This employee is already assigned to this branch in that period.')]);
        }
        if ($row['is_primary'] && (clone $others)->where('status', 'active')->where('is_primary', true)->exists()) {
            throw ValidationException::withMessages(['is_primary' => __('This employee already has an open primary assignment.')]);
        }
    }

    private function record(string $event, User $actor, int $id, Clinic $clinic): void
    {
        if (! $id) {
            throw new RuntimeException('The assignment write was cancelled.');
        }
        $this->audit->record('clinic.assignment_'.$event, 'employee_assignment', $id, $actor, clinicId: $clinic->id);
    }
}
