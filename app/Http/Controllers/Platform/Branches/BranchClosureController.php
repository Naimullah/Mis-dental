<?php

namespace App\Http\Controllers\Platform\Branches;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Enums\ClosurePhase;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveBranchClosureRequest;
use App\Models\Branches\BranchClosure;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Services\Clinics\BranchClosureQuery;
use App\Services\Clinics\BranchClosureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** T02.06 branch closures. There is deliberately no destroy action: closures are history. */
class BranchClosureController extends Controller
{
    public function index(Request $request, Clinic $clinic, ClinicBranch $branch, BranchClosureQuery $query, BranchClosureService $service): Response
    {
        $filters = $query->filters($request);
        $open = $clinic->status !== ClinicStatus::Closed && $branch->status !== BranchStatus::Closed;

        return Inertia::render('platform/tenants/clinics/branches/closures/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'branch' => $branch->only(['id', 'name', 'time_zone']),
            'branchClosuresUrl' => route('platform.tenants.clinics.branches.closures.index', [$clinic, $branch], false),
            'closures' => $query->paginate($branch, $filters, $service->now()),
            'filters' => $filters,
            'phases' => array_map(fn (ClosurePhase $phase): array => ['value' => $phase->value, 'label' => $phase->label()], ClosurePhase::cases()),
            'canManage' => $open && $request->user()->can(Permission::MANAGE_BRANCH_CLOSURES),
        ]);
    }

    public function show(Clinic $clinic, ClinicBranch $branch, BranchClosure $closure, BranchClosureQuery $query, BranchClosureService $service): JsonResponse
    {
        $closure->loadMissing('creator:id,name');

        return response()->json($query->row($closure, $branch->time_zone ?? 'UTC', $service->now()) + [
            'time_zone' => $branch->time_zone,
            'creator_name' => $closure->creator?->name,
        ]);
    }

    public function store(SaveBranchClosureRequest $request, Clinic $clinic, ClinicBranch $branch, BranchClosureService $service): RedirectResponse
    {
        $service->create($request->user(), $clinic, $branch, $request->validated());

        return back();
    }

    public function update(SaveBranchClosureRequest $request, Clinic $clinic, ClinicBranch $branch, BranchClosure $closure, BranchClosureService $service): RedirectResponse
    {
        $service->update($request->user(), $clinic, $branch, $closure, $request->validated());

        return back();
    }
}
