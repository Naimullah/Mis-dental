<?php

namespace App\Policies;

use App\Enums\PrescriptionStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Prescriptions\Prescription;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Prescriptions\PrescriptionDirectory;

final class PrescriptionItemPolicy
{
    public function __construct(
        private readonly PrescriptionPolicy $parent,
        private readonly BranchMembershipAccess $access,
        private readonly PrescriptionDirectory $directory,
    ) {}

    /** @return array{view:bool, medicines:bool, create:bool, update:bool} */
    public function grants(User $actor, ClinicBranch $branch): array
    {
        $permissions = $this->access->permissions($actor, $branch);
        $parent = $this->parent->abilities($actor, $branch);
        $edit = $parent['items'] && $parent['update'];

        return [
            'view' => $parent['items'],
            'medicines' => $parent['medicines'],
            'create' => $edit && in_array(Permission::CREATE_PRESCRIPTION_ITEMS, $permissions, true),
            'update' => $edit && in_array(Permission::UPDATE_PRESCRIPTION_ITEMS, $permissions, true),
        ];
    }

    /** Called only after loading a visible prescription through its branch. */
    public function canEdit(User $actor, ClinicBranch $branch, Prescription $row): bool
    {
        $can = $this->parent->abilities($actor, $branch);

        return $row->clinic_id === $branch->clinic_id && $row->branch_id === $branch->id
            && $row->status === PrescriptionStatus::Draft && $can['items'] && $can['update']
            && (! $row->examination_id || $can['examination']) && (! $row->session_id || $can['session'])
            && $this->parent->isPrescriber($actor, $branch, $row->dentist_id)
            && $this->directory->patients($branch)->where('patients.id', $row->patient_id)
                ->whereNotIn('patients.status', ['merged', 'deceased'])->exists();
    }
}
