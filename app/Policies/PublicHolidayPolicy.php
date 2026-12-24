<?php

namespace App\Policies;

use App\Models\Permissions\Permission;
use App\Models\Users\User;

/**
 * Platform permission check for public holidays (table 093). Every action also needs the view permission.
 * update edits a draft or confirmed holiday and reopens a cancelled one; confirm and cancel have their own.
 * Active platform accounts only; the platform owner or a role grant, never the open-access switch. Default is deny.
 */
final class PublicHolidayPolicy
{
    private const ACTIONS = [
        'view' => Permission::VIEW_PUBLIC_HOLIDAYS,
        'create' => Permission::CREATE_PUBLIC_HOLIDAYS,
        'update' => Permission::UPDATE_PUBLIC_HOLIDAYS,
        'confirm' => Permission::CONFIRM_PUBLIC_HOLIDAYS,
        'cancel' => Permission::CANCEL_PUBLIC_HOLIDAYS,
    ];

    public function allows(User $actor, string $action): bool
    {
        return isset(self::ACTIONS[$action]) && $actor->scope === 'platform' && $actor->is_active
            && $actor->can(Permission::VIEW_PUBLIC_HOLIDAYS) && $actor->can(self::ACTIONS[$action]);
    }

    public function authorize(?User $actor, string $action): void
    {
        abort_unless($actor !== null && $this->allows($actor, $action), 403);
    }

    /** @return array{view: bool, create: bool, update: bool, confirm: bool, cancel: bool} */
    public function abilities(?User $actor): array
    {
        $allows = fn (string $action): bool => $actor !== null && $this->allows($actor, $action);

        return ['view' => $allows('view'), 'create' => $allows('create'), 'update' => $allows('update'), 'confirm' => $allows('confirm'), 'cancel' => $allows('cancel')];
    }
}
