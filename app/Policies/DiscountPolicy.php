<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

/**
 * Branch permission check for invoice discounts: seeing the invoice and its discounts, plus the action's own permission.
 * Approve also covers reject and revoke; update covers edit, archive and restore. Default is deny.
 */
final class DiscountPolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_DISCOUNTS,
        'create' => Permission::CREATE_DISCOUNTS,
        'update' => Permission::UPDATE_DISCOUNTS,
        'approve' => Permission::APPROVE_DISCOUNTS,
    ];

    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function authorize(User $actor, ClinicBranch $branch, string $action): void
    {
        abort_if(! isset(self::ACTIONS[$action]), 403);
        $needed = [Permission::VIEW_INVOICES, Permission::VIEW_DISCOUNTS, self::ACTIONS[$action]];
        abort_if(array_diff($needed, $this->access->permissions($actor, $branch)) !== [], 403);
    }

    /** @return array<string, bool> What the actor may do with discounts at this branch. */
    public function abilities(User $actor, ClinicBranch $branch): array
    {
        $granted = $this->access->permissions($actor, $branch);
        $view = in_array(Permission::VIEW_INVOICES, $granted, true) && in_array(Permission::VIEW_DISCOUNTS, $granted, true);
        $abilities = ['view' => $view];
        foreach (self::ACTIONS as $action => $permission) {
            if ($action !== 'view') {
                $abilities[$action] = $view && in_array($permission, $granted, true);
            }
        }

        return $abilities;
    }
}
