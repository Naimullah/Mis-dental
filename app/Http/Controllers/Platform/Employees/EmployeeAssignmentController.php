<?php

namespace App\Http\Controllers\Platform\Employees;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveEmployeeAssignmentRequest;
use App\Models\Clinics\Clinic;
use App\Models\Employees\Employee;
use App\Models\Permissions\Permission;
use App\Services\Clinics\EmployeeAssignments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** T05.07 branch assignments. There is no delete: an assignment is ended or cancelled. */
class EmployeeAssignmentController extends Controller
{
    /** The sidebar page: every assignment, read only. */
    public function all(Request $request, EmployeeAssignments $assignments): Response
    {
        $filters = $assignments->filters($request);

        return Inertia::render('platform/tenants/clinics/employees/assignments', [
            'clinic' => null,
            'employee' => null,
            'assignmentsUrl' => route('platform.tenants.employee-assignments.index', [], false),
            'filters' => $filters,
            'assignments' => $assignments->paginate(null, $filters),
            'branches' => [],
            'positions' => [],
            'canManage' => false,
            'today' => now()->toDateString(),
        ]);
    }

    public function index(Request $request, Clinic $clinic, int $employee, EmployeeAssignments $assignments): Response
    {
        $record = Employee::query()->where('clinic_id', $clinic->id)->findOrFail($employee);
        $filters = $assignments->filters($request);
        $employeesUrl = route('platform.tenants.clinics.employees.index', $clinic, false);

        return Inertia::render('platform/tenants/clinics/employees/assignments', [
            'clinic' => $clinic->only(['id', 'name']),
            'employee' => $record->only(['id', 'employee_no', 'first_name', 'last_name', 'status']),
            'employeesUrl' => $employeesUrl,
            'assignmentsUrl' => "{$employeesUrl}/{$record->id}/assignments",
            'filters' => $filters,
            'assignments' => $assignments->paginate($record, $filters),
            'branches' => $clinic->branches()->orderBy('name')->get(['id', 'name', 'status'])
                ->map(fn ($branch): array => ['id' => $branch->id, 'name' => $branch->name, 'closed' => $branch->status === BranchStatus::Closed]),
            'positions' => DB::table('positions')->where('clinic_id', $clinic->id)->orderBy('title')->get(['id', 'title', 'is_active']),
            'canManage' => $clinic->status !== ClinicStatus::Closed && $request->user()->can(Permission::MANAGE_EMPLOYEE_ASSIGNMENTS),
            'today' => now()->toDateString(),
        ]);
    }

    public function store(SaveEmployeeAssignmentRequest $request, Clinic $clinic, int $employee, EmployeeAssignments $assignments): RedirectResponse
    {
        $assignments->create($request->user(), $clinic, $employee, $request->validated());

        return back();
    }

    public function update(SaveEmployeeAssignmentRequest $request, Clinic $clinic, int $employee, int $assignment, EmployeeAssignments $assignments): RedirectResponse
    {
        $assignments->update($request->user(), $clinic, $employee, $assignment, $request->validated());

        return back();
    }

    public function end(SaveEmployeeAssignmentRequest $request, Clinic $clinic, int $employee, int $assignment, EmployeeAssignments $assignments): RedirectResponse
    {
        $assignments->end($request->user(), $clinic, $employee, $assignment, $request->validated('ends_on'));

        return back();
    }

    public function cancel(Request $request, Clinic $clinic, int $employee, int $assignment, EmployeeAssignments $assignments): RedirectResponse
    {
        $assignments->cancel($request->user(), $clinic, $employee, $assignment);

        return back();
    }
}
