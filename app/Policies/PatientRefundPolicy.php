<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

/**
 * Branch permission check for patient refunds: view plus the action's own permission. Update covers editing a request
 * and rejecting one's own; approve covers approving and rejecting; pay sends the money. Default is deny.
 */
final class PatientRefundPolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_PATIENT_REFUNDS,
        'create' => Permission::CREATE_PATIENT_REFUNDS,
        'update' => Permission::UPDATE_PATIENT_REFUNDS,
        'approve' => Permission::APPROVE_PATIENT_REFUNDS,
        'pay' => Permission::PAY_PATIENT_REFUNDS,
    ];

    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function authorize(User $actor, ClinicBranch $branch, string $action): void
    {
        abort_unless($this->abilities($actor, $branch)[$action] ?? false, 403);
    }

    /** @return array<string, bool> What the actor may do with refunds at this branch. */
    public function abilities(User $actor, ClinicBranch $branch): array
    {
        $granted = $this->access->permissions($actor, $branch);
        $view = in_array(Permission::VIEW_PATIENT_REFUNDS, $granted, true);

        return array_map(fn (string $permission): bool => $view && in_array($permission, $granted, true), self::ACTIONS);
    }
}
