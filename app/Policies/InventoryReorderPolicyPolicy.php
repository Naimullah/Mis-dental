<?php

namespace App\Policies;

use App\Enums\BranchStatus;
use App\Enums\ClinicStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Clinics\ClinicManagementAccess;

final class InventoryReorderPolicyPolicy
{
    public function __construct(private BranchMembershipAccess $access, private ClinicManagementAccess $management) {}

    /** @return array{view:bool,create:bool,update:bool} */
    public function abilities(?User $actor, Clinic $clinic, ClinicBranch $branch): array
    {
        $denied = ['view' => false, 'create' => false, 'update' => false];
        if (! $actor || $clinic->status !== ClinicStatus::Active || $branch->status !== BranchStatus::Active
            || (int) $branch->clinic_id !== (int) $clinic->id) {
            return $denied;
        }
        $membership = $this->access->effectiveMembershipId($actor, $branch);
        if (! $membership || ! $this->management->isClinicAdministratorMembership($membership)) {
            return $denied;
        }
        $permissions = $this->access->permissions($actor, $branch);
        if (! in_array(Permission::VIEW_INVENTORY_REORDER_POLICIES, $permissions, true)) {
            return $denied;
        }

        return [
            'view' => true,
            'create' => in_array(Permission::CREATE_INVENTORY_REORDER_POLICIES, $permissions, true),
            'update' => in_array(Permission::UPDATE_INVENTORY_REORDER_POLICIES, $permissions, true),
        ];
    }

    public function authorize(?User $actor, Clinic $clinic, ClinicBranch $branch, string $action): void
    {
        abort_unless($this->abilities($actor, $clinic, $branch)[$action] ?? false, 403);
    }
}
