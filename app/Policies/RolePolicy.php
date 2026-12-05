<?php

namespace App\Policies;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;

/** P03.04 role administration is platform-only; default is deny. */
class RolePolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can(Permission::VIEW_ROLES);
    }

    public function create(User $actor): bool
    {
        return $actor->can(Permission::CREATE_ROLES);
    }

    /** System-role and closed-clinic protection stay in RoleService, which audits the refusal. */
    public function update(User $actor, Role $role): bool
    {
        return $actor->can(Permission::UPDATE_ROLES);
    }
}
