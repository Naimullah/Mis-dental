<?php

namespace App\Http\Controllers\Platform\Employees;

use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveEmployeeRequest;
use App\Models\Clinics\Clinic;
use App\Models\Employees\Employee;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Clinics\Employees;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** T05.03 employees. There is no delete: employment ends with the terminated status. */
class EmployeeController extends Controller
{
    /** The sidebar page: every clinic's employees, read only, with a way into each clinic. */
    public function all(Request $request, Employees $employees): Response
    {
        return $this->page($request, $employees, null);
    }

    public function index(Request $request, Clinic $clinic, Employees $employees): Response
    {
        return $this->page($request, $employees, $clinic);
    }

    public function store(SaveEmployeeRequest $request, Clinic $clinic, Employees $employees): RedirectResponse
    {
        $employees->save($request->user(), $clinic, null, $request->validated());

        return back();
    }

    public function update(SaveEmployeeRequest $request, Clinic $clinic, int $employee, Employees $employees): RedirectResponse
    {
        $employees->save($request->user(), $clinic, $employee, $request->validated());

        return back();
    }

    private function page(Request $request, Employees $employees, ?Clinic $clinic): Response
    {
        $filters = $employees->filters($request);
        $canManage = $clinic !== null && $clinic->status !== ClinicStatus::Closed
            && $request->user()->can(Permission::MANAGE_EMPLOYEES);

        return Inertia::render('platform/tenants/clinics/employees/index', [
            'clinic' => $clinic?->only(['id', 'name']),
            'clinicOptions' => $clinic === null ? Clinic::query()->orderBy('name')->orderBy('id')->get(['id', 'name']) : [],
            'employeesUrl' => $clinic === null
                ? route('platform.tenants.employees.index', [], false)
                : route('platform.tenants.clinics.employees.index', $clinic, false),
            'filters' => $filters,
            'employees' => $employees->paginate($clinic, $filters),
            'departments' => $clinic === null ? [] : DB::table('departments')->where('clinic_id', $clinic->id)->orderBy('name')->get(['id', 'name', 'is_active']),
            'positions' => $clinic === null ? [] : DB::table('positions')->where('clinic_id', $clinic->id)->orderBy('title')->get(['id', 'department_id', 'title', 'is_active']),
            // Accounts that are free to link: clinic users tied to no other clinic.
            'users' => $canManage
                ? User::query()->where('scope', 'clinic')
                    ->whereNotIn('id', fn ($other) => $other->select('user_id')->from('user_branch_memberships')->where('clinic_id', '<>', $clinic->id))
                    ->whereNotIn('id', Employee::query()->where('clinic_id', '<>', $clinic->id)->whereNotNull('user_id')->select('user_id'))
                    ->orderBy('name')->get(['id', 'name', 'username'])
                : [],
            'canManage' => $canManage,
            'canViewAssignments' => $request->user()->can(Permission::VIEW_EMPLOYEE_ASSIGNMENTS),
            'canViewDocuments' => $request->user()->can(Permission::VIEW_EMPLOYEE_DOCUMENTS),
        ]);
    }
}
