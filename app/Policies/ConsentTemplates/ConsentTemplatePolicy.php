<?php

namespace App\Policies\ConsentTemplates;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use Illuminate\Support\Facades\DB;

final class ConsentTemplatePolicy
{
    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function viewAny(User $actor, int $clinicId): bool
    {
        return $this->allowed($actor, $clinicId);
    }

    public function create(User $actor, int $clinicId): bool
    {
        return $this->allowed($actor, $clinicId, Permission::CREATE_CONSENT_TEMPLATES);
    }

    public function update(User $actor, int $clinicId): bool
    {
        return $this->allowed($actor, $clinicId, Permission::UPDATE_CONSENT_TEMPLATES);
    }

    public function delete(User $actor, int $clinicId): bool
    {
        return $this->allowed($actor, $clinicId, Permission::ARCHIVE_CONSENT_TEMPLATES);
    }

    public function restore(User $actor, int $clinicId): bool
    {
        return $this->allowed($actor, $clinicId, Permission::RESTORE_CONSENT_TEMPLATES);
    }

    private function allowed(User $actor, int $clinicId, ?string $action = null): bool
    {
        if ($actor->scope !== 'clinic' || ! $actor->is_active) {
            return false;
        }

        // Check explicit grants on the same effective membership, bypassing the
        // generic clinic_admin shortcut that returns the entire clinic catalog.
        $branches = ClinicBranch::query()->where('clinic_id', $clinicId)
            ->whereHas('clinic', fn ($query) => $query->where('status', 'active'))
            ->whereHas('memberships', fn ($query) => $query->where('user_id', $actor->id)
                ->where('clinic_id', $clinicId))->get();
        $required = array_filter([Permission::VIEW_CONSENT_TEMPLATES, $action]);
        foreach ($branches as $branch) {
            $membership = $this->access->effectiveMembershipId($actor, $branch);
            if ($membership === null) {
                continue;
            }
            $grants = DB::table('user_branch_roles as assignments')
                ->join('roles', 'roles.id', '=', 'assignments.role_id')
                ->join('role_permissions', 'role_permissions.role_id', '=', 'roles.id')
                ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
                ->where('assignments.membership_id', $membership)
                ->where('roles.scope', 'clinic')->where('roles.code', 'clinic_admin')
                ->where(fn ($query) => $query->whereNull('roles.clinic_id')->orWhere('roles.clinic_id', $clinicId))
                ->whereNull('permissions.deleted_at')->whereIn('permissions.code', $required)
                ->distinct()->count('permissions.code');
            if ($grants === count($required)) {
                return true;
            }
        }

        return false;
    }
}
