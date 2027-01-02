<?php

namespace App\Policies;

use App\Models\Permissions\Permission as P;
use App\Models\Users\User;

final class MedicineIngredientPolicy
{
    private const ACTIONS = [
        'view' => P::VIEW_MEDICINE_INGREDIENTS, 'create' => P::CREATE_MEDICINE_INGREDIENTS, 'replace' => P::UPDATE_MEDICINE_INGREDIENTS,
        'remove' => P::REMOVE_MEDICINE_INGREDIENTS, 'restore' => P::RESTORE_MEDICINE_INGREDIENTS,
    ];

    public function allows(User $actor, string $action): bool
    {
        return $actor->scope === 'platform' && $actor->is_active && isset(self::ACTIONS[$action])
            && $actor->can(P::VIEW_MEDICINES) && $actor->can(P::VIEW_INGREDIENTS)
            && ($action !== 'replace' || ($actor->can(P::CREATE_MEDICINE_INGREDIENTS) && $actor->can(P::REMOVE_MEDICINE_INGREDIENTS)))
            && $actor->can(P::VIEW_MEDICINE_INGREDIENTS) && $actor->can(self::ACTIONS[$action]);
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
