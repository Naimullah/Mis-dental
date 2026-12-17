<?php

namespace App\Policies;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\ClinicSetting;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientBranchAccess;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

final class PatientBranchAccessPolicy
{
    // Approved grant management permissions.
    public const VIEW = Permission::VIEW_PATIENT_BRANCH_ACCESS;

    public const GRANT = Permission::GRANT_PATIENT_BRANCH_ACCESS;

    public const REVOKE = Permission::REVOKE_PATIENT_BRANCH_ACCESS;

    public function __construct(private readonly BranchMembershipAccess $membership) {}

    /** The three grant abilities refuse when asked without the branch or records they act on. */
    public function viewAny(User $actor, ?ClinicBranch $operating = null): bool
    {
        return $operating !== null && $this->hasApprovedPermission($actor, $operating, self::VIEW);
    }

    public function view(User $actor, ClinicBranch $operating, PatientBranchAccess $grant): bool
    {
        return $this->viewAny($actor, $operating)
            && $grant->clinic_id === (int) $operating->clinic_id
            && $grant->branch_id === (int) $operating->id
            && $this->storedGrant($grant) !== null;
    }

    public function create(User $actor, ?ClinicBranch $operating = null, ?ClinicBranch $destination = null, ?int $patientId = null): bool
    {
        if ($operating === null || $destination === null || $patientId === null) {
            return false;
        }

        return (int) $operating->clinic_id === (int) $destination->clinic_id
            && (int) $operating->id !== (int) $destination->id
            && ClinicBranch::query()->where('clinic_id', $operating->clinic_id)
                ->whereKey($destination->id)->where('status', BranchStatus::Active->value)->exists()
            && $this->hasApprovedPermission($actor, $operating, self::GRANT)
            && $this->hasApprovedPermission($actor, $destination, self::GRANT)
            && Patient::query()->where('clinic_id', $operating->clinic_id)
                ->where('registered_at_branch_id', $operating->id)
                ->where('status', PatientStatus::Active->value)->whereKey($patientId)->exists();
    }

    public function regrant(User $actor, ClinicBranch $operating, ClinicBranch $destination, int $patientId): bool
    {
        return $this->create($actor, $operating, $destination, $patientId);
    }

    public function revoke(User $actor, ?ClinicBranch $operating = null, ?PatientBranchAccess $grant = null): bool
    {
        if ($operating === null || $grant === null || $grant->clinic_id !== (int) $operating->clinic_id
            || ! $this->revokeFromBranch($actor, $operating)) {
            return false;
        }

        $stored = $this->storedGrant($grant);
        if ($stored === null || $stored->grant_status !== 'active'
            || ! ClinicBranch::query()->where('clinic_id', $stored->clinic_id)->whereKey($stored->branch_id)->exists()) {
            return false;
        }
        $homeBranch = Patient::query()->where('clinic_id', $stored->clinic_id)
            ->whereKey($stored->patient_id)->value('registered_at_branch_id');

        return $homeBranch !== null
            && in_array((int) $operating->id, [(int) $homeBranch, $stored->branch_id], true);
    }

    public function revokeFromBranch(User $actor, ClinicBranch $operating): bool
    {
        return $this->hasApprovedPermission($actor, $operating, self::REVOKE);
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

    public function allowsGrantBasedClinicalAccess(User $actor, ClinicBranch $branch, int $patientId, string $privilege): bool
    {
        if (! in_array($privilege, [Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA, Permission::UPDATE_PATIENTS], true)) {
            return false;
        }
        $permissions = $this->effectivePermissions($actor, $branch);
        if (array_diff([Permission::VIEW_PATIENTS, $privilege], $permissions) !== []) {
            return false;
        }

        return $this->clinicalPatients($branch)->whereKey($patientId)->exists();
    }

    /**
     * Row scope for callers that have already enforced the operation's branch permissions.
     *
     * @return Builder<Patient>
     */
    public function clinicalPatients(ClinicBranch $branch): Builder
    {
        $grants = PatientBranchAccess::query()->selectRaw('1')->effective()
            ->whereColumn('patient_branch_access.clinic_id', 'patients.clinic_id')
            ->whereColumn('patient_branch_access.patient_id', 'patients.id')
            ->where('branch_id', $branch->id);
        $enabled = ClinicSetting::query()->selectRaw('1')
            ->join('clinics', 'clinics.id', '=', 'clinic_settings.clinic_id')
            ->join('clinic_branches', 'clinic_branches.clinic_id', '=', 'clinics.id')
            ->whereColumn('clinic_settings.clinic_id', 'patients.clinic_id')
            ->where('cross_branch_patient_access_enabled', true)
            ->where('clinics.status', ClinicStatus::Active->value)
            ->where('clinic_branches.id', $branch->id)->where('clinic_branches.status', BranchStatus::Active->value);

        return Patient::query()->where('patients.clinic_id', $branch->clinic_id)
            ->where(fn (Builder $scope) => $scope->where('registered_at_branch_id', $branch->id)
                ->orWhere(fn (Builder $crossBranch) => $crossBranch->where('status', PatientStatus::Active->value)
                    ->whereExists($enabled->toBase())->whereExists($grants->toBase())));
    }

    private function hasApprovedPermission(User $actor, ClinicBranch $branch, string $permission): bool
    {
        return in_array($permission, array_column(config()->array('permissions.definitions', []), 'code'), true)
            && in_array($permission, $this->effectivePermissions($actor, $branch), true);
    }

    private function storedGrant(PatientBranchAccess $grant): ?PatientBranchAccess
    {
        if (! $grant->exists) {
            return null;
        }

        return PatientBranchAccess::query()->where([
            'clinic_id' => $grant->clinic_id, 'patient_id' => $grant->patient_id, 'branch_id' => $grant->branch_id,
        ])->whereKey($grant->id)->first();
    }

    /** @return list<string> */
    private function effectivePermissions(User $actor, ClinicBranch $branch): array
    {
        if (! $actor->exists || $actor->getKey() === null || (string) Auth::id() !== (string) $actor->getKey()) {
            return [];
        }
        $current = ClinicBranch::query()->where('clinic_id', $branch->clinic_id)->whereKey($branch->id)->first();

        return $current === null ? [] : $this->membership->permissions($actor, $current);
    }
}
