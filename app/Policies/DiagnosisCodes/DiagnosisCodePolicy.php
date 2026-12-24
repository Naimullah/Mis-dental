<?php

namespace App\Policies\DiagnosisCodes;

use App\Models\Permissions\Permission;
use App\Models\Users\User;

final class DiagnosisCodePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::VIEW_DIAGNOSIS_CODES);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user) && $user->can(Permission::CREATE_DIAGNOSIS_CODES);
    }

    public function update(User $user): bool
    {
        return $this->viewAny($user) && $user->can(Permission::UPDATE_DIAGNOSIS_CODES);
    }

    public function delete(User $user): bool
    {
        return $this->viewAny($user) && $user->can(Permission::DELETE_DIAGNOSIS_CODES);
    }

    public function restore(User $user): bool
    {
        return $this->viewAny($user) && $user->can(Permission::RESTORE_DIAGNOSIS_CODES);
    }
}
