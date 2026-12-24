<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

final class PaymentMethodPolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_PAYMENT_METHODS,
        'store' => Permission::CREATE_PAYMENT_METHODS,
        'update' => Permission::UPDATE_PAYMENT_METHODS,
        'archive' => Permission::ARCHIVE_PAYMENT_METHODS,
        'restore' => Permission::RESTORE_PAYMENT_METHODS,
    ];

    public function __construct(private readonly BranchMembershipAccess $branches) {}

    public function allows(User $actor, string $action): bool
    {
        return isset(self::ACTIONS[$action]) && $actor->scope === 'platform' && $actor->is_active
            && $actor->can(Permission::VIEW_PAYMENT_METHODS) && $actor->can(self::ACTIONS[$action]);
    }

    public function authorize(User $actor, string $action): void
    {
        abort_unless($this->allows($actor, $action), 403);
    }

    public function authorizeCatalog(User $actor, ClinicBranch $branch): void
    {
        abort_unless(in_array(Permission::BRANCH_VIEW_PAYMENT_METHODS, $this->branches->permissions($actor, $branch), true), 403);
    }
}
