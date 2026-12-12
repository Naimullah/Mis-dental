<?php

namespace App\Policies;

use App\Models\ClinicBranch;
use App\Models\ClinicSetting;
use App\Models\Patient;
use App\Models\PatientBranchAccess;
use App\Models\Permission;
use App\Models\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\PatientBranchAccessService;
use Illuminate\Support\Facades\Auth;

final class PatientBranchAccessPolicy
{
       // Approved grant management permissions.
    public const VIEW = Permission::VIEW_PATIENT_BRANCH_ACCESS;

    public const GRANT = Permission::GRANT_PATIENT_BRANCH_ACCESS;

    public const REVOKE = Permission::REVOKE_PATIENT_BRANCH_ACCESS;

    public function __construct(private readonly BranchMembershipAccess $membership) {}

    public function viewAny(User $actor, ClinicBranch $operating): bool
    {
        return $this->hasApprovedPermission($actor, $operating, self::VIEW);
    }

    public function view(User $actor, ClinicBranch $operating, PatientBranchAccess $grant): bool
    {
        return $this->viewAny($actor, $operating)
            && $grant->clinic_id === (int) $operating->clinic_id
            && $grant->branch_id === (int) $operating->id
            && $this->storedGrant($grant) !== null;
    }

    public function create(User $actor, ClinicBranch $operating, ClinicBranch $destination, int $patientId): bool
    {
        return (int) $operating->clinic_id === (int) $destination->clinic_id
            && $this->hasApprovedPermission($actor, $operating, self::GRANT)
            && $this->hasApprovedPermission($actor, $destination, self::GRANT)
            && Patient::query()->where('clinic_id', $operating->clinic_id)->whereKey($patientId)->exists();
    }

    public function regrant(User $actor, ClinicBranch $operating, ClinicBranch $destination, int $patientId): bool
    {
        return $this->create($actor, $operating, $destination, $patientId);
    }

    public function revoke(User $actor, ClinicBranch $operating, ?PatientBranchAccess $grant): bool
    {
        if ($grant === null || $grant->clinic_id !== (int) $operating->clinic_id
            || ! $this->hasApprovedPermission($actor, $operating, self::REVOKE)) {
            return false;
        }

        $stored = $this->storedGrant($grant);
        if ($stored === null || $stored->grant_status !== 'active') {
            return false;
        }
        $homeBranch = Patient::query()->where('clinic_id', $stored->clinic_id)
            ->whereKey($stored->patient_id)->value('registered_at_branch_id');

        return $homeBranch !== null
            && in_array((int) $operating->id, [(int) $homeBranch, $stored->branch_id], true);
    }

    public function update(User $actor, PatientBranchAccess $grant): bool
    {
        return false;
    }

    public function delete(User $actor, PatientBranchAccess $grant): bool
    {
        return false;
    }

    public function forceDelete(User $actor, PatientBranchAccess $grant): bool
    {
        return false;
    }

    public function restore(User $actor, PatientBranchAccess $grant): bool
    {
        return false;
    }

    /** A future grant-based decision only. Existing patient routes do not call it. */
    public function allowsGrantBasedClinicalAccess(User $actor, ClinicBranch $branch, int $patientId, string $privilege): bool
    {
        if (! in_array($privilege, [Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA, Permission::UPDATE_PATIENTS], true)) {
            return false;
        }
        $permissions = $this->effectivePermissions($actor, $branch);
        if (array_diff([Permission::VIEW_PATIENTS, $privilege], $permissions) !== []) {
            return false;
        }

        $homeBranch = Patient::query()->where('clinic_id', $branch->clinic_id)
            ->whereKey($patientId)->value('registered_at_branch_id');
        $settings = ClinicSetting::query()->where('clinic_id', $branch->clinic_id)->first();
        if ($homeBranch === null || $settings === null
            || ((int) $homeBranch !== (int) $branch->id && ! $settings->cross_branch_patient_access_enabled)) {
            return false;
        }

        return ! $settings->require_patient_grant
            || app(PatientBranchAccessService::class)->hasActiveGrant((int) $branch->clinic_id, $patientId, (int) $branch->id);
    }

    private function hasApprovedPermission(User $actor, ClinicBranch $branch, string $permission): bool
    {
        return collect(config('permissions.definitions', []))->contains('code', $permission)
            && in_array($permission, $this->effectivePermissions($actor, $branch), true);
    }

    private function storedGrant(PatientBranchAccess $grant): ?PatientBranchAccess
    {
        if (! $grant->exists) {
            return null;
        }

        return PatientBranchAccess::query()->where([
            'clinic_id' => $grant->clinic_id, 'patient_id' => $grant->patient_id, 'branch_id' => $grant->branch_id,
        ])->find($grant->getKey());
    }

    /** @return list<string> */
    private function effectivePermissions(User $actor, ClinicBranch $branch): array
    {
        if (! $actor->exists || $actor->getKey() === null || (string) Auth::id() !== (string) $actor->getKey()) {
            return [];
        }
        $current = ClinicBranch::query()->where('clinic_id', $branch->clinic_id)->find($branch->getKey());

        return $current === null ? [] : $this->membership->permissions($actor, $current);
    }
}
