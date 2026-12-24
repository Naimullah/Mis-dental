<?php

namespace App\Policies;

use App\Models\Permissions\Permission;
use App\Models\Users\User;

final class AdministrativeAreaTranslationPolicy
{
    /** @return array{view: bool, create: bool, update: bool} */
    public function abilities(?User $actor): array
    {
        $view = $actor !== null && app(AdministrativeAreaPolicy::class)->allows($actor, 'view')
            && $actor->can(Permission::VIEW_ADMINISTRATIVE_AREA_TRANSLATIONS);
        $write = $view && $actor->can(Permission::UPDATE_ADMINISTRATIVE_AREAS);

        return [
            'view' => $view,
            'create' => $write && $actor->can(Permission::CREATE_ADMINISTRATIVE_AREA_TRANSLATIONS),
            'update' => $write && $actor->can(Permission::UPDATE_ADMINISTRATIVE_AREA_TRANSLATIONS),
        ];
    }
}
