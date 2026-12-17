<?php

namespace App\Policies\MedicalConditions;

use App\Models\Permissions\Permission;
use App\Models\Users\User;

final class MedicalConditionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::VIEW_MEDICAL_CONDITIONS);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user) && $user->can(Permission::CREATE_MEDICAL_CONDITIONS);
    }

    public function update(User $user): bool
    {
        return $this->viewAny($user) && $user->can(Permission::UPDATE_MEDICAL_CONDITIONS);
    }

    public function delete(User $user): bool
    {
        return $this->viewAny($user) && $user->can(Permission::DELETE_MEDICAL_CONDITIONS);
    }

    public function restore(User $user): bool
    {
        return $this->viewAny($user) && $user->can(Permission::RESTORE_MEDICAL_CONDITIONS);
    }
}
