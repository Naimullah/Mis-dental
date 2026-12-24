<?php

namespace App\Policies;

use App\Models\Permissions\Permission;
use App\Models\Users\User;

/**
 * Platform permission check for identity document types (table 092). Every action also needs the view permission.
 * update covers editing the name and pattern and deactivating or reactivating a type; there is no delete or archive.
 * Active platform accounts only; the platform owner or a role grant, never the open-access switch. Default is deny.
 */
final class IdentityDocumentTypePolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_IDENTITY_DOCUMENT_TYPES,
        'create' => Permission::CREATE_IDENTITY_DOCUMENT_TYPES,
        'update' => Permission::UPDATE_IDENTITY_DOCUMENT_TYPES,
    ];

    public function allows(User $actor, string $action): bool
    {
        return isset(self::ACTIONS[$action]) && $actor->scope === 'platform' && $actor->is_active
            && $actor->can(Permission::VIEW_IDENTITY_DOCUMENT_TYPES) && $actor->can(self::ACTIONS[$action]);
    }

    public function authorize(?User $actor, string $action): void
    {
        abort_unless($actor !== null && $this->allows($actor, $action), 403);
    }

    /** @return array{view: bool, create: bool, update: bool} */
    public function abilities(?User $actor): array
    {
        return [
            'view' => $actor !== null && $this->allows($actor, 'view'),
            'create' => $actor !== null && $this->allows($actor, 'create'),
            'update' => $actor !== null && $this->allows($actor, 'update'),
        ];
    }
}
