<?php

namespace App\Http\Controllers\Platform\Departments;

use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Services\Clinics\Departments;
use App\Support\SafeText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

/** T05.01 departments of one clinic. There is no delete. */
class DepartmentController extends Controller
{
    public function index(Request $request, Clinic $clinic, Departments $departments): Response
    {
        $filters = $departments->filters($request);

        return Inertia::render('platform/tenants/clinics/departments/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'departmentsUrl' => route('platform.tenants.clinics.departments.index', $clinic, false),
            'filters' => $filters,
            'departments' => $departments->paginate($clinic, $filters),
            'canManage' => $clinic->status !== ClinicStatus::Closed && $request->user()->can(Permission::MANAGE_DEPARTMENTS),
        ]);
    }

    /** The sidebar page: every clinic's departments, read only, with a way into each clinic. */
    public function all(Request $request, Departments $departments): Response
    {
        $filters = $departments->filters($request);

        return Inertia::render('platform/tenants/clinics/departments/index', [
            'clinic' => null,
            'clinicOptions' => Clinic::query()->orderBy('name')->orderBy('id')->get(['id', 'name']),
            'departmentsUrl' => route('platform.tenants.departments.index', [], false),
            'filters' => $filters,
            'departments' => $departments->paginate(null, $filters),
            'canManage' => false,
        ]);
    }

    public function store(Request $request, Clinic $clinic, Departments $departments): RedirectResponse
    {
        $departments->create($request->user(), $clinic, $this->name($request));

        return back();
    }

    public function update(Request $request, Clinic $clinic, int $department, Departments $departments): RedirectResponse
    {
        $departments->rename($request->user(), $clinic, $department, $this->name($request));

        return back();
    }

    public function status(Request $request, Clinic $clinic, int $department, Departments $departments): RedirectResponse
    {
        $request->validate(['is_active' => ['required', 'boolean'], 'name' => ['missing'], 'clinic_id' => ['missing']]);
        $departments->setActive($request->user(), $clinic, $department, $request->boolean('is_active'));

        return back();
    }

    private function name(Request $request): string
    {
        $input = $request->all();
        if (is_string($input['name'] ?? null)) {
            $input['name'] = SafeText::normalize($input['name']);
        }

        return Validator::make($input, [
            'name' => ['bail', 'required', 'string', 'max:120', SafeText::rule()],
            'id' => ['missing'],
            'clinic_id' => ['missing'],
            'is_active' => ['missing'],
        ], [], ['name' => mb_strtolower(__('Name'))])->validate()['name'];
    }
}
