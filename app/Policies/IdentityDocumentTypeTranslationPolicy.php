<?php

namespace App\Policies;

use App\Models\Permissions\Permission;
use App\Models\Users\User;

final class IdentityDocumentTypeTranslationPolicy
{
    public function canSubmit(?User $actor, mixed $changes): bool
    {
        $abilities = $this->abilities($actor);
        if (! $abilities['create'] && ! $abilities['update']) {
            return false;
        }
        foreach (is_array($changes) ? $changes : [] as $row) {
            $action = $row['action'] ?? null;
            if (($action === 'create' && ! $abilities['create'])
                || (in_array($action, ['update', 'remove', 'restore'], true) && ! $abilities['update'])) {
                return false;
            }
        }

        return true;
    }

    /** @return array{view: bool, create: bool, update: bool} */
    public function abilities(?User $actor): array
    {
        $view = $actor !== null && app(IdentityDocumentTypePolicy::class)->allows($actor, 'view')
            && $actor->can(Permission::VIEW_IDENTITY_DOCUMENT_TYPE_TRANSLATIONS);
        $write = $view && $actor->can(Permission::UPDATE_IDENTITY_DOCUMENT_TYPES);

        return [
            'view' => $view,
            'create' => $write && $actor->can(Permission::CREATE_IDENTITY_DOCUMENT_TYPE_TRANSLATIONS),
            'update' => $write && $actor->can(Permission::UPDATE_IDENTITY_DOCUMENT_TYPE_TRANSLATIONS),
        ];
    }
}
