<?php

namespace App\Policies;

use App\Models\Permissions\Permission as P;
use App\Models\Users\User;

final class MedicinePolicy
{
    private const ACTIONS = [
        'view' => P::VIEW_MEDICINES, 'create' => P::CREATE_MEDICINES, 'update' => P::UPDATE_MEDICINES,
        'delete' => P::DELETE_MEDICINES, 'restore' => P::RESTORE_MEDICINES,
    ];

    public function allows(User $actor, string $action): bool
    {
        return $actor->scope === 'platform' && $actor->is_active && isset(self::ACTIONS[$action])
            && $actor->can(P::VIEW_MEDICINES) && $actor->can(self::ACTIONS[$action]);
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
