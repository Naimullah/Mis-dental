<?php

namespace App\Policies\FindingCodes;

use App\Models\Permissions\Permission;
use App\Models\Users\User;

final class FindingCodePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::VIEW_FINDING_CODES);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user) && $user->can(Permission::CREATE_FINDING_CODES);
    }

    public function update(User $user): bool
    {
        return $this->viewAny($user) && $user->can(Permission::UPDATE_FINDING_CODES);
    }

    public function delete(User $user): bool
    {
        return $this->viewAny($user) && $user->can(Permission::DELETE_FINDING_CODES);
    }

    public function restore(User $user): bool
    {
        return $this->viewAny($user) && $user->can(Permission::RESTORE_FINDING_CODES);
    }
}
