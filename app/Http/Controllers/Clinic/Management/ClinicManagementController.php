<?php

namespace App\Http\Controllers\Clinic\Management;

use App\Enums\MembershipStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveBranchMembershipRequest;
use App\Http\Requests\UpdateClinicSettingsRequest;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Clinics\ClinicSetting;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Clinics\BranchMembershipQuery;
use App\Services\Clinics\BranchMembershipService;
use App\Services\Clinics\BranchRoleAssignments;
use App\Services\Clinics\BranchRoleQuery;
use App\Services\Clinics\ClinicManagementAccess;
use App\Services\Clinics\ClinicSettingsService;
use App\Services\Teeth\ToothNumbering;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class ClinicManagementController extends Controller
{
    public function branches(Request $request, Clinic $clinic, ClinicManagementAccess $access, BranchMembershipAccess $branchAccess): Response
    {
        $access->authorize($request->user(), $clinic, Permission::VIEW_CLINIC_BRANCHES_SCOPED);
        $canManageMemberships = $request->user()->can(Permission::MANAGE_CLINIC_MEMBERSHIPS_SCOPED);

        return Inertia::render('clinic/management/branches', [
            'clinic' => $clinic->only(['id', 'code', 'name']),
            'branches' => $clinic->branches()->orderByDesc('is_main_branch')->orderBy('code')
                ->get(['id', 'code', 'name', 'status', 'time_zone', 'is_main_branch'])
                ->map(fn (ClinicBranch $branch): array => [
                    ...$branch->only(['id', 'code', 'name', 'status', 'time_zone', 'is_main_branch']),
                    'memberships_url' => $canManageMemberships
                        ? route('clinic.branches.memberships.index', [$clinic, $branch], false)
                        : null,
                    'licenses_url' => in_array(Permission::VIEW_BRANCH_LICENSES_SCOPED, $branchAccess->permissions($request->user(), $branch), true)
                        ? route('clinic.branches.licenses.index', [$clinic, $branch], false)
                        : null,
                ]),
        ]);
    }

    public function settings(Request $request, Clinic $clinic, ClinicManagementAccess $access, ToothNumbering $numbering): Response
    {
        $access->authorize($request->user(), $clinic, Permission::VIEW_CLINIC_SETTINGS_SCOPED);

        return Inertia::render('platform/tenants/clinic-settings/show', [
            'clinic' => $clinic->only(['id', 'code', 'name']),
            'settings' => $clinic->settings()->firstOrNew(),
            'numberingSystems' => $numbering->activeSystems(app()->getLocale()),
            'paperSizes' => ClinicSetting::PAPER_SIZES,
            'canManage' => $clinic->status->value !== 'closed'
                && $request->user()->can(Permission::UPDATE_CLINIC_SETTINGS_SCOPED),
            'settingsUrl' => route('clinic.settings.show', $clinic, false),
            'portalActivationBlocked' => ! $clinic->settings()->value('patient_portal_enabled'),
        ]);
    }

    public function updateSettings(
        UpdateClinicSettingsRequest $request,
        Clinic $clinic,
        ClinicSettingsService $settings,
    ): RedirectResponse {
        $settings->updateScoped($request->user(), $clinic, $request->validated());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Clinic settings saved.')]);

        return to_route('clinic.settings.show', $clinic);
    }

    public function memberships(
        Request $request,
        Clinic $clinic,
        ClinicBranch $branch,
        ClinicManagementAccess $access,
        BranchMembershipQuery $query,
    ): Response {
        $access->authorize($request->user(), $clinic, Permission::VIEW_CLINIC_MEMBERSHIPS_SCOPED);
        $filters = $query->filters($request);
        $url = route('clinic.branches.memberships.index', [$clinic, $branch], false);
        $canManage = $request->user()->can(Permission::MANAGE_CLINIC_MEMBERSHIPS_SCOPED);

        return Inertia::render('platform/tenants/clinics/branches/memberships/index', [
            'clinic' => $clinic->only(['id', 'name']),
            'branch' => $branch->only(['id', 'name', 'time_zone']),
            'branchMembershipsUrl' => $url,
            'branchesUrl' => route('clinic.branches.index', $clinic, false),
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
            'isOpen' => $clinic->status->value !== 'closed' && $branch->status->value !== 'closed',
            'canViewRoles' => true,
        ]);
    }

    public function grantMembership(
        SaveBranchMembershipRequest $request,
        Clinic $clinic,
        ClinicBranch $branch,
        BranchMembershipService $service,
    ): RedirectResponse {
        $service->grantScoped($request->user(), $clinic, $branch, $request->validated());

        return back();
    }

    public function updateMembership(
        SaveBranchMembershipRequest $request,
        Clinic $clinic,
        ClinicBranch $branch,
        int $membership,
        BranchMembershipService $service,
    ): RedirectResponse {
        $service->updateScoped($request->user(), $clinic, $branch, $membership, $request->validated());

        return back();
    }

    public function changeMembershipStatus(
        Request $request,
        Clinic $clinic,
        ClinicBranch $branch,
        int $membership,
        BranchMembershipService $service,
    ): RedirectResponse {
        $status = $request->validate(['status' => ['required', Rule::enum(MembershipStatus::class)]])['status'];
        $service->changeStatusScoped($request->user(), $clinic, $branch, $membership, MembershipStatus::from($status));

        return back();
    }

    public function roles(
        Request $request,
        Clinic $clinic,
        ClinicBranch $branch,
        int $membership,
        ClinicManagementAccess $access,
        BranchRoleQuery $query,
    ): Response {
        $access->authorize($request->user(), $clinic, Permission::VIEW_CLINIC_MEMBERSHIPS_SCOPED);
        $member = $branch->memberships()->with('user:id,name,username')->where('clinic_id', $clinic->id)->findOrFail($membership);
        $filters = $query->filters($request);
        $isRevoked = $member->status === MembershipStatus::Revoked;
        $canManage = ! $isRevoked && $request->user()->can(Permission::MANAGE_CLINIC_MEMBERSHIP_ROLES_SCOPED);
        $membershipsUrl = route('clinic.branches.memberships.index', [$clinic, $branch], false);
        $rolesUrl = "{$membershipsUrl}/{$member->id}/roles";

        return Inertia::render('platform/tenants/clinics/branches/memberships/roles', [
            'clinic' => $clinic->only(['id', 'name']),
            'branch' => $branch->only(['id', 'name', 'time_zone']),
            'member' => ['name' => $member->user->name, 'username' => $member->user->username, 'status' => $member->status->label()],
            'membershipsUrl' => $membershipsUrl,
            'rolesUrl' => $rolesUrl,
            'assignments' => $query->paginate($member, $branch, $filters),
            'filters' => $filters,
            'options' => $canManage && $clinic->status->value !== 'closed' && $branch->status->value !== 'closed'
                ? BranchRoleAssignments::clinicAssignableRoles($clinic->id)
                    ->whereNotIn('id', fn ($assigned) => $assigned->select('role_id')->from('user_branch_roles')->where('membership_id', $member->id))
                    ->orderBy('name')->orderBy('id')->get(['id', 'name', 'code'])
                : [],
            'canManage' => $canManage,
            'isOpen' => $clinic->status->value !== 'closed' && $branch->status->value !== 'closed',
            'isRevoked' => $isRevoked,
            'clinicRoleAssignment' => true,
        ]);
    }

    public function assignRole(
        Request $request,
        Clinic $clinic,
        ClinicBranch $branch,
        int $membership,
        BranchRoleAssignments $service,
    ): RedirectResponse {
        $input = $request->validate([
            'role_id' => ['required', 'integer'],
            'membership_id' => ['missing'],
            'assigned_by' => ['missing'],
            'assigned_at' => ['missing'],
        ]);
        $service->assignScoped($request->user(), $clinic, $branch, $membership, (int) $input['role_id']);

        return back();
    }

    public function removeRole(
        Request $request,
        Clinic $clinic,
        ClinicBranch $branch,
        int $membership,
        int $role,
        BranchRoleAssignments $service,
    ): RedirectResponse {
        $service->removeScoped($request->user(), $clinic, $branch, $membership, $role);

        return back();
    }
}
