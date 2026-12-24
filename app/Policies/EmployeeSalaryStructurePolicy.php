<?php

namespace App\Policies;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Models\Users\UserBranchMembership;
use Illuminate\Support\Facades\DB;

final class EmployeeSalaryStructurePolicy
{
    public const ACTIONS = [
        'view' => Permission::VIEW_EMPLOYEE_SALARY_STRUCTURES,
        'view_sensitive' => Permission::VIEW_SENSITIVE_EMPLOYEE_SALARY_STRUCTURES,
        'create' => Permission::CREATE_EMPLOYEE_SALARY_STRUCTURES,
        'update' => Permission::UPDATE_EMPLOYEE_SALARY_STRUCTURES,
        'approve' => Permission::APPROVE_EMPLOYEE_SALARY_STRUCTURES,
        'delete' => Permission::DELETE_EMPLOYEE_SALARY_STRUCTURES,
        'restore' => Permission::RESTORE_EMPLOYEE_SALARY_STRUCTURES,
    ];

    /** @return array<string, bool> */
    public function abilities(?User $actor, Clinic $clinic): array
    {
        $deny = array_fill_keys(array_keys(self::ACTIONS), false);
        if (! $actor?->is_active || $actor->scope !== 'clinic' || $clinic->status !== ClinicStatus::Active) {
            return $deny;
        }

        // The grant must belong to an effective clinic_admin membership in this clinic.
        $now = UserBranchMembership::stamp(now());
        $grants = DB::table('user_branch_memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->join('clinic_branches as b', 'b.id', '=', 'm.branch_id')
            ->join('clinics as c', 'c.id', '=', 'm.clinic_id')
            ->join('user_branch_roles as ur', 'ur.membership_id', '=', 'm.id')
            ->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->join('role_permissions as rp', 'rp.role_id', '=', 'r.id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('m.clinic_id', $clinic->id)->whereColumn('b.clinic_id', 'm.clinic_id')
            ->where('u.id', $actor->id)->where('u.scope', 'clinic')->where('u.is_active', true)
            ->where('c.status', ClinicStatus::Active->value)->where('b.status', BranchStatus::Active->value)
            ->where('m.status', 'active')->where('m.starts_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('m.ends_at')->orWhere('m.ends_at', '>', $now))
            ->where('r.scope', 'clinic')->where('r.code', 'clinic_admin')
            ->where(fn ($q) => $q->whereNull('r.clinic_id')->orWhere('r.clinic_id', $clinic->id))
            ->whereNull('p.deleted_at')->whereIn('p.code', self::ACTIONS)->pluck('p.code');

        if (! $grants->containsStrict(self::ACTIONS['view'])) {
            return $deny;
        }

        $can = array_map(fn (string $code): bool => $grants->containsStrict($code), self::ACTIONS);
        if (! $can['view_sensitive']) {
            return [...$deny, 'view' => true];
        }

        return $can;
    }

    public function authorize(User $actor, Clinic $clinic, string $action): void
    {
        abort_unless($this->abilities($actor, $clinic)[$action] ?? false, 403);
    }
}
