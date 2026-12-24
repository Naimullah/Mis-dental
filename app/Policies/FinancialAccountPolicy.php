<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

/** Branch permission check for financial accounts: the view permission plus the action's own. Default is deny. */
final class FinancialAccountPolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_FINANCIAL_ACCOUNTS,
        'create' => Permission::CREATE_FINANCIAL_ACCOUNTS,
        'update' => Permission::UPDATE_FINANCIAL_ACCOUNTS,
        'archive' => Permission::ARCHIVE_FINANCIAL_ACCOUNTS,
        'restore' => Permission::RESTORE_FINANCIAL_ACCOUNTS,
        'reveal' => Permission::REVEAL_FINANCIAL_ACCOUNTS,
    ];

    public function __construct(private readonly BranchMembershipAccess $access) {}

    public function authorize(User $actor, ClinicBranch $branch, string $action): void
    {
        abort_if(! isset(self::ACTIONS[$action]), 403);
        abort_if(array_diff([Permission::VIEW_FINANCIAL_ACCOUNTS, self::ACTIONS[$action]], $this->access->permissions($actor, $branch)) !== [], 403);
    }

    /** @return array<string, bool> The write and reveal abilities the actor has at this branch. */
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
