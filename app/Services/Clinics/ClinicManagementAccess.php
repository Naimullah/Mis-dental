<?php

namespace App\Services\Clinics;

use App\Enums\ClinicStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use Illuminate\Support\Facades\DB;

final class ClinicManagementAccess
{
    private const ADMIN_EXEMPT_PERMISSIONS = [
        Permission::VIEW_CLINIC_DASHBOARD,
        Permission::VIEW_CLINIC_BRANCH_DASHBOARD,
        Permission::VIEW_CLINIC_USERS_SCOPED,
        Permission::VIEW_CLINIC_BRANCHES_SCOPED,
        Permission::VIEW_CLINIC_MEMBERSHIPS_SCOPED,
        Permission::VIEW_CLINIC_SETTINGS_SCOPED,
    ];

    public function __construct(private readonly BranchMembershipAccess $access) {}

    public static function requiresAdministrator(string $permission): bool
    {
        return ! in_array($permission, self::ADMIN_EXEMPT_PERMISSIONS, true);
    }

    public function authorize(User $actor, Clinic $clinic, string $permission): void
    {
        abort_unless($actor->scope === 'clinic' && $actor->is_active && $clinic->status === ClinicStatus::Active, 403);

        if (self::requiresAdministrator($permission)) {
            $isAdministrator = DB::table('user_branch_memberships')
                ->join('user_branch_roles', 'user_branch_roles.membership_id', '=', 'user_branch_memberships.id')
                ->join('roles', 'roles.id', '=', 'user_branch_roles.role_id')
                ->where('user_branch_memberships.user_id', $actor->id)
                ->where('user_branch_memberships.clinic_id', $clinic->id)
                ->where('user_branch_memberships.status', 'active')
                ->where('user_branch_memberships.starts_at', '<=', now()->utc()->format('Y-m-d H:i:s'))
                ->where(fn ($query) => $query->whereNull('user_branch_memberships.ends_at')
                    ->orWhere('user_branch_memberships.ends_at', '>', now()->utc()->format('Y-m-d H:i:s')))
                ->where('roles.scope', 'clinic')
                ->where('roles.code', 'clinic_admin')
                ->exists();
            abort_unless($isAdministrator, 403);
        }

        $allowed = ClinicBranch::query()->where('clinic_id', $clinic->id)->get()
            ->contains(fn (ClinicBranch $branch): bool => in_array(
                $permission,
                $this->access->permissions($actor, $branch),
                true,
            ));
        abort_unless($allowed, 403);
    }

    public function hasOtherActiveAdministrator(Clinic $clinic, int $exceptMembershipId): bool
    {
        $now = now()->utc()->format('Y-m-d H:i:s');

        return DB::table('user_branch_memberships')
            ->join('users', 'users.id', '=', 'user_branch_memberships.user_id')
            ->join('clinic_branches', 'clinic_branches.id', '=', 'user_branch_memberships.branch_id')
            ->join('user_branch_roles', 'user_branch_roles.membership_id', '=', 'user_branch_memberships.id')
            ->join('roles', 'roles.id', '=', 'user_branch_roles.role_id')
            ->where('user_branch_memberships.clinic_id', $clinic->id)
            ->where('user_branch_memberships.id', '<>', $exceptMembershipId)
            ->where('user_branch_memberships.status', 'active')
            ->where('user_branch_memberships.starts_at', '<=', $now)
            ->where(fn ($query) => $query->whereNull('user_branch_memberships.ends_at')
                ->orWhere('user_branch_memberships.ends_at', '>', $now))
            ->where('users.scope', 'clinic')
            ->where('users.is_active', true)
            ->whereNotIn('clinic_branches.status', ['suspended', 'closed'])
            ->where('roles.scope', 'clinic')
            ->where('roles.code', 'clinic_admin')
            ->exists();
    }

    public function isClinicAdministratorMembership(int $membershipId): bool
    {
        return DB::table('user_branch_roles')
            ->join('roles', 'roles.id', '=', 'user_branch_roles.role_id')
            ->where('user_branch_roles.membership_id', $membershipId)
            ->where('roles.scope', 'clinic')
            ->where('roles.code', 'clinic_admin')
            ->exists();
    }
}
