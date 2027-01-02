<?php

namespace App\Policies;

use App\Models\Permissions\Permission as P;
use App\Models\Users\User;

final class IngredientPolicy
{
    private const ACTIONS = [
        'view' => P::VIEW_INGREDIENTS, 'create' => P::CREATE_INGREDIENTS, 'update' => P::UPDATE_INGREDIENTS,
        'delete' => P::DELETE_INGREDIENTS, 'restore' => P::RESTORE_INGREDIENTS,
    ];

    public function allows(User $actor, string $action): bool
    {
        return $actor->scope === 'platform' && $actor->is_active && isset(self::ACTIONS[$action])
            && $actor->can(P::VIEW_INGREDIENTS) && $actor->can(self::ACTIONS[$action]);
    }

    /** @return array<string, bool> */
    public function abilities(User $actor): array
    {
        $can = [];
        foreach (array_keys(self::ACTIONS) as $action) {
            $can[$action] = $this->allows($actor, $action);
        }

        return $can;
    }
}
