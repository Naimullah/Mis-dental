<?php

namespace App\Policies;

use App\Models\Permissions\Permission;
use App\Models\Users\User;

/**
 * Platform permission check for measurement units (table 122). Every action also needs the view permission. Active
 * platform accounts only; the platform owner or a role grant, never the open-access switch. Default is deny.
 */
final class MeasurementUnitPolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_MEASUREMENT_UNITS,
        'create' => Permission::CREATE_MEASUREMENT_UNITS,
        'update' => Permission::UPDATE_MEASUREMENT_UNITS,
    ];

    public function allows(User $actor, string $action): bool
    {
        return isset(self::ACTIONS[$action]) && $actor->scope === 'platform' && $actor->is_active
            && $actor->can(Permission::VIEW_MEASUREMENT_UNITS) && $actor->can(self::ACTIONS[$action]);
    }

    public function authorize(?User $actor, string $action): void
    {
        abort_unless($actor !== null && $this->allows($actor, $action), 403);
    }

    /** @return array{view: bool, create: bool, update: bool} */
    public function abilities(?User $actor): array
    {
        $allows = fn (string $action): bool => $actor !== null && $this->allows($actor, $action);

        return ['view' => $allows('view'), 'create' => $allows('create'), 'update' => $allows('update')];
    }
}
