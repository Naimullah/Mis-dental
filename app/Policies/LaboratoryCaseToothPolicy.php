<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

/** Branch permission check for case teeth: patient view, case view, teeth view and the action's own permission. */
final class LaboratoryCaseToothPolicy
{
    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function authorize(User $actor, ClinicBranch $branch, string $action): void
    {
        abort_unless($this->allows($actor, $branch, $action), 403);
    }

    public function allows(User $actor, ClinicBranch $branch, string $action): bool
    {
        $required = match ($action) {
            'view' => [],
            'create' => [Permission::CREATE_LABORATORY_CASE_TEETH],
            'update' => [Permission::UPDATE_LABORATORY_CASE_TEETH],
            default => null,
        };

        return $required !== null && array_diff([Permission::VIEW_PATIENTS, Permission::VIEW_LABORATORY_CASES,
            Permission::VIEW_LABORATORY_CASE_TEETH, ...$required], $this->access->permissions($actor, $branch)) === [];
    }
}
