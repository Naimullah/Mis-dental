<?php

namespace App\Policies;

use App\Models\Permissions\Permission;
use App\Models\Users\User;

/**
 * Platform permission check for exchange rates (table 145). Every action also needs the view permission.
 * Active platform accounts only; the platform owner or a role grant, never the open-access switch. Default is deny.
 */
final class ExchangeRatePolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_EXCHANGE_RATES,
        'create' => Permission::CREATE_EXCHANGE_RATES,
        'update' => Permission::UPDATE_EXCHANGE_RATES,
        'archive' => Permission::ARCHIVE_EXCHANGE_RATES,
        'restore' => Permission::RESTORE_EXCHANGE_RATES,
    ];

    public function allows(?User $actor, string $action): bool
    {
        return $actor !== null && isset(self::ACTIONS[$action]) && $actor->scope === 'platform' && $actor->is_active
            && $actor->can(Permission::VIEW_EXCHANGE_RATES) && $actor->can(self::ACTIONS[$action]);
    }

    public function authorize(?User $actor, string $action): void
    {
        abort_unless($this->allows($actor, $action), 403);
    }

    /** @return array{create: bool, update: bool, archive: bool, restore: bool} */
    public function abilities(?User $actor): array
    {
        return ['create' => $this->allows($actor, 'create'), 'update' => $this->allows($actor, 'update'),
            'archive' => $this->allows($actor, 'archive'), 'restore' => $this->allows($actor, 'restore')];
    }
}
