<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

/**
 * Branch permission check for patient credit notes: view plus the action's own permission. Update covers editing and
 * cancelling a draft; approve covers approving, posting and cancelling an approved note. Default is deny.
 */
final class PatientCreditNotePolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_PATIENT_CREDIT_NOTES,
        'create' => Permission::CREATE_PATIENT_CREDIT_NOTES,
        'update' => Permission::UPDATE_PATIENT_CREDIT_NOTES,
        'approve' => Permission::APPROVE_PATIENT_CREDIT_NOTES,
    ];

    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function authorize(User $actor, ClinicBranch $branch, string $action): void
    {
        abort_unless($this->abilities($actor, $branch)[$action] ?? false, 403);
    }

    /** @return array<string, bool> What the actor may do with credit notes at this branch. */
    public function abilities(User $actor, ClinicBranch $branch): array
    {
        $granted = $this->access->permissions($actor, $branch);
        $view = in_array(Permission::VIEW_PATIENT_CREDIT_NOTES, $granted, true);

        return array_map(fn (string $permission): bool => $view && in_array($permission, $granted, true), self::ACTIONS);
    }
}
