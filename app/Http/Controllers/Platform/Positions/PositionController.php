<?php

namespace App\Http\Controllers\Platform\Positions;

use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\SavePositionRequest;
use App\Models\Clinics\Clinic;
use App\Models\Departments\Department;
use App\Models\Permissions\Permission;
use App\Services\Clinics\Positions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PositionController extends Controller
{
    public function index(Request $request, Clinic $clinic, int $department, Positions $positions): Response
    {
        $parent = Department::query()->where('clinic_id', $clinic->id)->findOrFail($department);
        $filters = $positions->filters($request);

        return Inertia::render('platform/tenants/clinics/departments/positions/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'department' => $parent->only(['id', 'name', 'is_active']),
            'positionsUrl' => route('platform.tenants.clinics.departments.positions.index', [$clinic, $parent], false),
            'filters' => $filters,
            'positions' => $positions->paginate($parent, $filters),
            'canViewTranslations' => $request->user()->can(Permission::VIEW_POSITION_TRANSLATIONS),
            'canManage' => $clinic->status !== ClinicStatus::Closed && $request->user()->can(Permission::MANAGE_POSITIONS),
        ]);
    }

    public function store(SavePositionRequest $request, Clinic $clinic, int $department, Positions $positions): RedirectResponse
    {
        $positions->save($request->user(), $clinic, $department, null, $request->validated('title'));

        return back();
    }

    public function update(SavePositionRequest $request, Clinic $clinic, int $department, int $position, Positions $positions): RedirectResponse
    {
        $positions->save($request->user(), $clinic, $department, $position, $request->validated('title'));

        return back();
    }

    public function status(Request $request, Clinic $clinic, int $department, int $position, Positions $positions): RedirectResponse
    {
        $request->validate([
            'is_active' => ['required', 'boolean'],
            'title' => ['missing'],
            'clinic_id' => ['missing'],
            'department_id' => ['missing'],
        ]);
        $positions->setActive($request->user(), $clinic, $department, $position, $request->boolean('is_active'));

        return back();
    }
}
