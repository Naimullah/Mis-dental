<?php

namespace App\Policies\ToothStatusCodes;

use App\Models\Permissions\Permission;
use App\Models\Users\User;

final class ToothStatusCodePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::VIEW_TOOTH_STATUS_CODES);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user) && $user->can(Permission::CREATE_TOOTH_STATUS_CODES);
    }

    public function update(User $user): bool
    {
        return $this->viewAny($user) && $user->can(Permission::UPDATE_TOOTH_STATUS_CODES);
    }

    public function delete(User $user): bool
    {
        return $this->viewAny($user) && $user->can(Permission::DELETE_TOOTH_STATUS_CODES);
    }

    public function restore(User $user): bool
    {
        return $this->viewAny($user) && $user->can(Permission::RESTORE_TOOTH_STATUS_CODES);
    }
}
