<?php

namespace App\Policies;

use App\Models\Permissions\Permission;
use App\Models\Users\User;

/**
 * Platform permission check for country languages: the view permission plus the action's own (create links a language,
 * update sets or clears the default and removes a link). Active platform accounts only; the platform owner or a role
 * grant, never the open-access switch. Default is deny.
 */
final class CountryLocalePolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_COUNTRY_LOCALES,
        'create' => Permission::CREATE_COUNTRY_LOCALES,
        'update' => Permission::UPDATE_COUNTRY_LOCALES,
    ];

    public function allows(User $actor, string $action): bool
    {
        return isset(self::ACTIONS[$action]) && $actor->scope === 'platform' && $actor->is_active
            && $actor->can(Permission::VIEW_COUNTRY_LOCALES) && $actor->can(self::ACTIONS[$action]);
    }

    public function authorize(User $actor, string $action): void
    {
        abort_unless($this->allows($actor, $action), 403);
    }

    /** @return array{view: bool, create: bool, update: bool} */
    public function abilities(User $actor): array
    {
        return ['view' => $this->allows($actor, 'view'), 'create' => $this->allows($actor, 'create'), 'update' => $this->allows($actor, 'update')];
    }
}
