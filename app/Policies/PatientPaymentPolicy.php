<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

/** Branch permission check for patient_payments: the view permission plus the action's own. Default is deny. */
final class PatientPaymentPolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_PATIENT_PAYMENTS,
        'create' => Permission::CREATE_PATIENT_PAYMENTS,
        'update' => Permission::UPDATE_PATIENT_PAYMENTS,
        'post' => Permission::POST_PATIENT_PAYMENTS,
        'reverse' => Permission::REVERSE_PATIENT_PAYMENTS,
        'reason' => Permission::VIEW_REVERSAL_REASON_PATIENT_PAYMENTS,
    ];

    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function authorize(User $actor, ClinicBranch $branch, string $action): void
    {
        abort_if(! isset(self::ACTIONS[$action]), 403);
        abort_if(array_diff([Permission::VIEW_PATIENT_PAYMENTS, self::ACTIONS[$action]], $this->access->permissions($actor, $branch)) !== [], 403);
    }

    /** @return array<string, bool> The write abilities the actor has at this branch. */
    public function abilities(User $actor, ClinicBranch $branch): array
    {
        $granted = $this->access->permissions($actor, $branch);
        $abilities = [];
        foreach (self::ACTIONS as $action => $permission) {
            if ($action !== 'view') {
                $abilities[$action] = in_array($permission, $granted, true);
            }
        }

        return $abilities;
    }
}
