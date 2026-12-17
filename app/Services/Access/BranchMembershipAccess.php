<?php

namespace App\Services\Access;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Enums\MembershipStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Users\User;
use App\Models\Users\UserBranchMembership;
use Illuminate\Support\Facades\DB;

/**
 * T04.01/T04.02: the one answer to "may this clinic user work in this branch right now, and
 * with which permissions?". Reads the database every time, so changes apply at once.
 */
class BranchMembershipAccess
{
    public function allows(User $user, ClinicBranch $branch): bool
    {
        return $this->effectiveMembershipId($user, $branch) !== null;
    }

    public function effectiveMembershipId(User $user, ClinicBranch $branch): ?int
    {
        $now = UserBranchMembership::stamp(now());

        $id = UserBranchMembership::query()
            ->join('users', 'users.id', '=', 'user_branch_memberships.user_id')
            ->join('clinic_branches', 'clinic_branches.id', '=', 'user_branch_memberships.branch_id')
            ->join('clinics', 'clinics.id', '=', 'user_branch_memberships.clinic_id')
            ->where('user_branch_memberships.user_id', $user->getKey())
            ->where('user_branch_memberships.branch_id', $branch->getKey())
            ->where('user_branch_memberships.status', MembershipStatus::Active->value)
            ->where('user_branch_memberships.starts_at', '<=', $now)
            ->where(fn ($query) => $query->whereNull('user_branch_memberships.ends_at')
                ->orWhere('user_branch_memberships.ends_at', '>', $now))
            ->where('users.is_active', true)
            ->where('users.scope', 'clinic')
            ->whereNotIn('clinic_branches.status', [BranchStatus::Suspended->value, BranchStatus::Closed->value])
            ->whereNotIn('clinics.status', [ClinicStatus::Suspended->value, ClinicStatus::Closed->value])
            ->value('user_branch_memberships.id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Permission codes from the roles of the membership in effect now. A clinic role never
     * grants a platform permission, even if one was attached to it by mistake.
     *
     * @return list<string>
     */
    public function permissions(User $user, ClinicBranch $branch): array
    {
        $membershipId = $this->effectiveMembershipId($user, $branch);

        if ($membershipId === null) {
            return [];
        }

        return DB::table('user_branch_roles')
            ->join('roles', 'roles.id', '=', 'user_branch_roles.role_id')
            ->join('role_permissions', 'role_permissions.role_id', '=', 'roles.id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('user_branch_roles.membership_id', $membershipId)
            ->where('roles.scope', 'clinic')
            // A shared built-in role, or one of this clinic's own.
            ->where(fn ($owner) => $owner->whereNull('roles.clinic_id')
                ->orWhere('roles.clinic_id', $branch->clinic_id))
            ->where('permissions.code', 'not like', 'platform.%')
            ->whereNull('permissions.deleted_at')
            ->distinct()
            ->orderBy('permissions.code')
            ->pluck('permissions.code')
            ->all();
    }
}
