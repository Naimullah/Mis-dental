<?php

namespace App\Policies\MedicalConditions;

use App\Models\Permissions\Permission;
use App\Models\Users\User;

/** Default deny: every ability also needs the parent catalog view permission. */
final class MedicalConditionTranslationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::VIEW_MEDICAL_CONDITIONS)
            && $user->can(Permission::VIEW_MEDICAL_CONDITION_TRANSLATIONS);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user) && $user->can(Permission::CREATE_MEDICAL_CONDITION_TRANSLATIONS);
    }

    public function update(User $user): bool
    {
        return $this->viewAny($user) && $user->can(Permission::UPDATE_MEDICAL_CONDITION_TRANSLATIONS);
    }
}
