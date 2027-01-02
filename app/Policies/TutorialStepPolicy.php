<?php

namespace App\Policies;

use App\Models\Permissions\Permission as P;
use App\Models\Users\User;

final class TutorialStepPolicy
{
    private const GRANTS = [
        'view' => P::VIEW_TUTORIAL_STEPS,
        'create' => P::CREATE_TUTORIAL_STEPS,
        'update' => P::UPDATE_TUTORIAL_STEPS,
        'archive' => P::ARCHIVE_TUTORIAL_STEPS,
        'restore' => P::RESTORE_TUTORIAL_STEPS,
    ];

    public function allows(?User $actor, string $action): bool
    {
        if (! $actor || ! $actor->is_active || $actor->scope !== 'platform' || ! isset(self::GRANTS[$action])) {
            return false;
        }
        $manager = $actor->can(P::MANAGE_TUTORIALS);

        return ($manager || $actor->can(P::VIEW_TUTORIAL_STEPS))
            && (($manager && in_array($action, ['view', 'create', 'update'], true)) || $actor->can(self::GRANTS[$action]));
    }

    /** @return array<string,bool> */
    public function abilities(User $actor): array
    {
        $abilities = [];
        foreach (array_keys(self::GRANTS) as $action) {
            $abilities[$action] = $this->allows($actor, $action);
        }

        return $abilities;
    }
}
