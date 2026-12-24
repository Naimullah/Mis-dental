<?php

namespace App\Policies;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;

final class PaymentAllocationPolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_PAYMENT_ALLOCATIONS,
        'create' => Permission::CREATE_PAYMENT_ALLOCATIONS,
        'update' => Permission::UPDATE_PAYMENT_ALLOCATIONS,
    ];

    public function __construct(private BranchMembershipAccess $access) {}

    public function authorize(User $actor, ClinicBranch $branch, string $action): array
    {
        $grants = $this->access->permissions($actor, $branch);
        $abilities = array_map(fn ($code) => in_array($code, $grants, true), self::ACTIONS);
        abort_unless($abilities['view'] && ($abilities[$action] ?? false), 403);

        return $abilities;
    }
}
