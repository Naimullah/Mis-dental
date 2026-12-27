<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

/**
 * Branch permission check for laboratory cases: patient view, case view and the action's own permission. Notes need the
 * sensitive patient data permission, and linking a treatment plan item needs permission to view treatment plans.
 */
final class LaboratoryCasePolicy
{
    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function authorize(User $actor, ClinicBranch $branch, string ...$actions): void
    {
        foreach ($actions as $action) {
            abort_unless($this->allows($actor, $branch, $action), 403);
        }
    }

    public function allows(User $actor, ClinicBranch $branch, string $action): bool
    {
        $required = match ($action) {
            'view' => [],
            'create' => [Permission::CREATE_LABORATORY_CASES],
            'update' => [Permission::UPDATE_LABORATORY_CASES],
            'notes' => [Permission::VIEW_SENSITIVE_PATIENT_DATA],
            'plan_items' => [Permission::VIEW_TREATMENT_PLANS],
            default => null,
        };

        return $required !== null && array_diff([Permission::VIEW_PATIENTS, Permission::VIEW_LABORATORY_CASES, ...$required],
            $this->access->permissions($actor, $branch)) === [];
    }
}
