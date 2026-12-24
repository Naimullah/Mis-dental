<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

/** Branch permission check for dental findings; every action also needs patient and examination view access. */
final class DentalFindingPolicy
{
    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function authorize(User $actor, ClinicBranch $branch, string $action): void
    {
        $required = match ($action) {
            'view' => Permission::VIEW_DENTAL_FINDINGS,
            'create' => Permission::CREATE_DENTAL_FINDINGS,
            'update' => Permission::UPDATE_DENTAL_FINDINGS,
            'withdraw' => Permission::WITHDRAW_DENTAL_FINDINGS,
            default => abort(403),
        };
        abort_if(array_diff([Permission::VIEW_PATIENTS, Permission::VIEW_EXAMINATIONS, Permission::VIEW_DENTAL_FINDINGS, $required],
            $this->access->permissions($actor, $branch)) !== [], 403);
    }
}
