<?php

namespace App\Http\Controllers\Platform\Users;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Enums\MembershipStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveBranchMembershipRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Clinics\BranchMembershipQuery;
use App\Services\Clinics\BranchMembershipService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** T04.01 branch memberships. There is deliberately no destroy action: access is revoked, not deleted. */
class BranchMembershipController extends Controller
{
    public function index(Request $request, Clinic $clinic, ClinicBranch $branch, BranchMembershipQuery $query): Response
    {
        $filters = $query->filters($request);
        $canManage = $request->user()->can(Permission::MANAGE_BRANCH_MEMBERSHIPS);

        return Inertia::render('platform/tenants/clinics/branches/memberships/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'branch' => $branch->only(['id', 'name', 'time_zone']),
            'branchMembershipsUrl' => route('platform.tenants.clinics.branches.memberships.index', [$clinic, $branch], false),
            'memberships' => $query->paginate($branch, $filters),
            'filters' => $filters,
            'statuses' => array_map(fn (MembershipStatus $status): array => ['value' => $status->value, 'label' => $status->label()], MembershipStatus::cases()),
            'users' => $canManage
                ? User::query()->where('scope', 'clinic')->where('is_active', true)
                    ->whereNotIn('id', fn ($other) => $other->select('user_id')->from('user_branch_memberships')->where('clinic_id', '<>', $clinic->id))
                    ->whereNotIn('id', fn ($other) => $other->select('user_id')->from('employees')->where('clinic_id', '<>', $clinic->id)->whereNotNull('user_id'))
                    ->orderBy('name')->orderBy('id')->get(['id', 'name', 'username'])
                : [],
            'canManage' => $canManage,
            'canViewRoles' => $request->user()->can(Permission::VIEW_BRANCH_ROLES),
            'isOpen' => $clinic->status !== ClinicStatus::Closed && $branch->status !== BranchStatus::Closed,
        ]);
    }

    public function store(SaveBranchMembershipRequest $request, Clinic $clinic, ClinicBranch $branch, BranchMembershipService $service): RedirectResponse
    {
        $service->grant($request->user(), $clinic, $branch, $request->validated());

        return back();
    }

    public function update(SaveBranchMembershipRequest $request, Clinic $clinic, ClinicBranch $branch, int $membership, BranchMembershipService $service): RedirectResponse
    {
        $service->update($request->user(), $clinic, $branch, $membership, $request->validated());

        return back();
    }

    public function status(Request $request, Clinic $clinic, ClinicBranch $branch, int $membership, BranchMembershipService $service): RedirectResponse
    {
        $status = $request->validate(['status' => ['required', Rule::enum(MembershipStatus::class)]])['status'];
        $service->changeStatus($request->user(), $clinic, $branch, $membership, MembershipStatus::from($status));

        return back();
    }
}
