<?php

namespace App\Policies;

use App\Models\Permissions\Permission;
use App\Models\Users\User;

final class TutorialStepTranslationPolicy
{
    public function allows(?User $actor, string $action): bool
    {
        if (! $actor || ! $actor->is_active || $actor->scope !== 'platform'
            || ! $actor->can(Permission::VIEW_TUTORIAL_STEP_TRANSLATIONS)) {
            return false;
        }

        return match ($action) {
            'view' => true,
            'create' => $actor->can(Permission::CREATE_TUTORIAL_STEP_TRANSLATIONS),
            'update' => $actor->can(Permission::UPDATE_TUTORIAL_STEP_TRANSLATIONS),
            default => false,
        };
    }
}
