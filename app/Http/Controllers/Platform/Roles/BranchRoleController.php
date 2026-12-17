<?php

namespace App\Http\Controllers\Platform\Roles;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Enums\MembershipStatus;
use App\Http\Controllers\Controller;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Services\Clinics\BranchRoleAssignments;
use App\Services\Clinics\BranchRoleQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** T04.02 clinic roles of one branch membership. */
class BranchRoleController extends Controller
{
    public function index(Request $request, Clinic $clinic, ClinicBranch $branch, int $membership, BranchRoleQuery $query): Response
    {
        $membership = $branch->memberships()->with('user:id,name,username')->where('clinic_id', $clinic->id)->findOrFail($membership);
        $filters = $query->filters($request);
        $frozen = $membership->status === MembershipStatus::Revoked;
        $canManage = ! $frozen && $request->user()->can(Permission::MANAGE_BRANCH_ROLES);
        $isOpen = $clinic->status !== ClinicStatus::Closed && $branch->status !== BranchStatus::Closed;
        $membershipsUrl = route('platform.tenants.clinics.branches.memberships.index', [$clinic, $branch], false);

        return Inertia::render('platform/tenants/clinics/branches/memberships/roles', [
            'clinic' => $clinic->only(['id', 'name']),
            'branch' => $branch->only(['id', 'name', 'time_zone']),
            'member' => [
                'name' => $membership->user->name,
                'username' => $membership->user->username,
                'status' => $membership->status->label(),
            ],
            'membershipsUrl' => $membershipsUrl,
            'branchMembershipsUrl' => $membershipsUrl,
            'rolesUrl' => "{$membershipsUrl}/{$membership->id}/roles",
            'assignments' => $query->paginate($membership, $branch, $filters),
            'filters' => $filters,
            'options' => $canManage && $isOpen
                ? BranchRoleAssignments::assignableRoles($clinic->id)
                    ->whereNotIn('id', fn ($assigned) => $assigned->select('role_id')->from('user_branch_roles')->where('membership_id', $membership->id))
                    ->orderBy('name')->orderBy('id')->get(['id', 'name', 'code'])
                : [],
            'canManage' => $canManage,
            'isOpen' => $isOpen,
            'isRevoked' => $frozen,
        ]);
    }

    public function store(Request $request, Clinic $clinic, ClinicBranch $branch, int $membership, BranchRoleAssignments $service): RedirectResponse
    {
        $input = $request->validate([
            'role_id' => ['required', 'integer'],
            'membership_id' => ['missing'],
            'assigned_by' => ['missing'],
            'assigned_at' => ['missing'],
        ], [], ['role_id' => mb_strtolower(__('Role'))]);
        $service->assign($request->user(), $clinic, $branch, $membership, (int) $input['role_id']);

        return back();
    }

    public function destroy(Request $request, Clinic $clinic, ClinicBranch $branch, int $membership, int $role, BranchRoleAssignments $service): RedirectResponse
    {
        $service->remove($request->user(), $clinic, $branch, $membership, $role);

        return back();
    }
}
