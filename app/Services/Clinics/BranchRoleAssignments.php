<?php

namespace App\Services\Clinics;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Enums\MembershipStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Roles\Role;
use App\Models\Users\User;
use App\Models\Users\UserBranchMembership;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * T04.02 assign and remove the clinic roles of one branch membership. A new membership starts
 * with none; a revoked membership keeps what it had. The audit log holds the removal history.
 */
class BranchRoleAssignments
{
    private const UNAPPROVED_PERMISSION_PREFIXES = [
        'clinic.patient_allergies.',
        'clinic.patient_medical_conditions.',
        'clinic.patient_medications.',
        'clinic.medical_conditions.',
        'clinic.examinations.',
        'clinic.dental_findings.',
        'clinic.diagnoses.',
        'clinic.treatment_plans.',
        'clinic.treatment_plan_items.',
        'clinic.treatment_sessions.',
        'portal.patient_consents.',
    ];

    public function __construct(private readonly AuditTrail $audit) {}

    public function assign(User $actor, Clinic $clinic, ClinicBranch $branch, int $membershipId, int $roleId): void
    {
        $this->write($actor, $clinic, $branch, $membershipId, function (Clinic $clinic, ClinicBranch $branch, UserBranchMembership $membership) use ($actor, $roleId): void {
            if ($clinic->status === ClinicStatus::Closed || $branch->status === BranchStatus::Closed) {
                throw ValidationException::withMessages(['role_id' => __('A closed clinic or branch cannot be changed.')]);
            }
            if (! self::assignableRoles($clinic->id)->whereKey($roleId)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['role_id' => __('Choose a role of this clinic.')]);
            }

            $added = DB::table('user_branch_roles')->insertOrIgnore([
                'membership_id' => $membership->id,
                'role_id' => $roleId,
                'assigned_by' => $actor->id,
                'assigned_at' => UserBranchMembership::stamp(now()),
            ]);
            if ($added === 1) {
                $this->record('assigned', $actor, $membership, $roleId);
            }
        });
    }

    public function assignScoped(User $actor, Clinic $clinic, ClinicBranch $branch, int $membershipId, int $roleId): void
    {
        $this->write($actor, $clinic, $branch, $membershipId, function (Clinic $clinic, ClinicBranch $branch, UserBranchMembership $membership) use ($actor, $roleId): void {
            if ($clinic->status === ClinicStatus::Closed || $branch->status === BranchStatus::Closed) {
                throw ValidationException::withMessages(['role_id' => __('A closed clinic or branch cannot be changed.')]);
            }
            if (! self::clinicAssignableRoles($clinic->id)->whereKey($roleId)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['role_id' => __('Choose an approved non-administrator clinic role.')]);
            }

            $added = DB::table('user_branch_roles')->insertOrIgnore([
                'membership_id' => $membership->id,
                'role_id' => $roleId,
                'assigned_by' => $actor->id,
                'assigned_at' => UserBranchMembership::stamp(now()),
            ]);
            if ($added === 1) {
                $this->record('assigned', $actor, $membership, $roleId);
            }
        }, true);
    }

    /** Removing a role only takes access away, so it also works when the clinic or branch is closed. */
    public function remove(User $actor, Clinic $clinic, ClinicBranch $branch, int $membershipId, int $roleId): void
    {
        $this->write($actor, $clinic, $branch, $membershipId, function (Clinic $clinic, ClinicBranch $branch, UserBranchMembership $membership) use ($actor, $roleId): void {
            if (DB::table('user_branch_roles')->where(['membership_id' => $membership->id, 'role_id' => $roleId])->delete() === 1) {
                $this->record('removed', $actor, $membership, $roleId);
            }
        });
    }

    public function removeScoped(User $actor, Clinic $clinic, ClinicBranch $branch, int $membershipId, int $roleId): void
    {
        $this->write($actor, $clinic, $branch, $membershipId, function (Clinic $clinic, ClinicBranch $branch, UserBranchMembership $membership) use ($actor, $roleId): void {
            $role = Role::query()->whereKey($roleId)->where('scope', 'clinic')->firstOrFail();
            if ($role->code === 'clinic_admin'
                && ! app(ClinicManagementAccess::class)->hasOtherActiveAdministrator($clinic, $membership->id)) {
                throw ValidationException::withMessages(['role_id' => __('The last active clinic administrator role cannot be removed.')]);
            }
            if (DB::table('user_branch_roles')->where(['membership_id' => $membership->id, 'role_id' => $roleId])->delete() === 1) {
                $this->record('removed', $actor, $membership, $roleId);
            }
        }, true);
    }

    /**
     * The shared built-in clinic roles and this clinic's own roles. Platform roles are never assignable.
     *
     * @return Builder<Role>
     */
    public static function assignableRoles(int $clinicId)
    {
        return Role::query()->where('scope', 'clinic')->where(fn ($owner) => $owner
            ->where(fn ($shared) => $shared->where('is_system', true)->whereNull('clinic_id'))
            ->orWhere(fn ($own) => $own->where('is_system', false)->where('clinic_id', $clinicId)));
    }

    /** Shared system clinic roles a clinic administrator may grant; custom and administrator roles stay platform-managed. */
    public static function clinicAssignableRoles(int $clinicId)
    {
        return self::assignableRoles($clinicId)->where('is_system', true)->whereNull('clinic_id')->where('code', '<>', 'clinic_admin')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('role_permissions')
                    ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
                    ->whereColumn('role_permissions.role_id', 'roles.id')
                    ->where(function ($permissions): void {
                        $permissions->where('permissions.code', Permission::VIEW_SENSITIVE_PATIENT_DATA);
                        foreach (self::UNAPPROVED_PERMISSION_PREFIXES as $prefix) {
                            $permissions->orWhere('permissions.code', 'like', $prefix.'%');
                        }
                    });
            });
    }

    /** @param callable(Clinic, ClinicBranch, UserBranchMembership): void $operation */
    private function write(User $actor, Clinic $clinic, ClinicBranch $branch, int $membershipId, callable $operation, bool $scoped = false): void
    {
        if ($scoped) {
            app(ClinicManagementAccess::class)->authorize($actor, $clinic, Permission::MANAGE_CLINIC_MEMBERSHIP_ROLES_SCOPED);
        } else {
            Gate::forUser($actor)->authorize(Permission::MANAGE_BRANCH_ROLES);
        }

        DB::transaction(function () use ($clinic, $branch, $membershipId, $operation): void {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinic->id);
            $resolvedBranch = $clinic->branches()->lockForUpdate()->findOrFail($branch->id);
            abort_unless($resolvedBranch instanceof ClinicBranch, 404);
            $membership = $resolvedBranch->memberships()->where('clinic_id', $clinic->id)->lockForUpdate()->findOrFail($membershipId);
            if ($membership->status === MembershipStatus::Revoked) {
                throw ValidationException::withMessages(['role_id' => __('A revoked membership cannot be changed.')]);
            }

            $operation($clinic, $resolvedBranch, $membership);
        });
    }

    private function record(string $event, User $actor, UserBranchMembership $membership, int $roleId): void
    {
        $this->audit->record('branch.role_'.$event, 'user_branch_role', $membership->id.':'.$roleId, $actor,
            clinicId: $membership->clinic_id);
    }
}
