<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

/**
 * Branch permission check for case history: patient view, case view and history view. Events have no create, update
 * or delete permission: the case actions write them. Notes need the sensitive patient data permission.
 */
final class LaboratoryCaseEventPolicy
{
    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function authorize(User $actor, ClinicBranch $branch): void
    {
        abort_unless($this->allows($actor, $branch, 'view'), 403);
    }

    public function allows(User $actor, ClinicBranch $branch, string $action): bool
    {
        $required = match ($action) {
            'view' => [],
            'notes' => [Permission::VIEW_SENSITIVE_PATIENT_DATA],
            default => null,
        };

        return $required !== null && array_diff([Permission::VIEW_PATIENTS, Permission::VIEW_LABORATORY_CASES,
            Permission::VIEW_LABORATORY_CASE_EVENTS, ...$required], $this->access->permissions($actor, $branch)) === [];
    }
}
