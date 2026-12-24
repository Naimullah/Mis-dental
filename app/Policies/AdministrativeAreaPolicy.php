<?php

namespace App\Policies;

use App\Models\Permissions\Permission;
use App\Models\Users\User;

/** All actions also require view access to this platform catalog. */
final class AdministrativeAreaPolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_ADMINISTRATIVE_AREAS,
        'create' => Permission::CREATE_ADMINISTRATIVE_AREAS,
        'update' => Permission::UPDATE_ADMINISTRATIVE_AREAS,
        'archive' => Permission::ARCHIVE_ADMINISTRATIVE_AREAS,
        'restore' => Permission::RESTORE_ADMINISTRATIVE_AREAS,
        'export' => Permission::EXPORT_ADMINISTRATIVE_AREAS,
    ];

    public function allows(User $actor, string $action): bool
    {
        return isset(self::ACTIONS[$action]) && $actor->scope === 'platform' && $actor->is_active
            && $actor->can(Permission::VIEW_ADMINISTRATIVE_AREAS) && $actor->can(self::ACTIONS[$action]);
    }

    public function authorize(?User $actor, string $action): void
    {
        abort_unless($actor !== null && $this->allows($actor, $action), 403);
    }

    /** @return array<string, bool> */
    public function abilities(User $actor): array
    {
        return array_map(fn (string $permission): bool => $actor->can($permission) && $this->allows($actor, 'view'), self::ACTIONS);
    }
}
