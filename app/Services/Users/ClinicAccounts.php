<?php

namespace App\Services\Users;

use App\Models\Permissions\Permission;
use App\Models\Users\User;

/** Clinic user accounts follow the platform account rules; only the scope and permission differ. */
class ClinicAccounts extends PlatformAccounts
{
    protected function scope(): string
    {
        return 'clinic';
    }

    protected function permission(): string
    {
        return Permission::MANAGE_CLINIC_USERS;
    }

    /** @param array<string, mixed> $input */
    public function saveScoped(User $actor, User $account, array $input, string $operation): void
    {
        $permission = match ($operation) {
            'create' => Permission::CREATE_CLINIC_USERS_SCOPED,
            'update' => Permission::UPDATE_CLINIC_USERS_SCOPED,
            default => throw new \InvalidArgumentException('Unsupported clinic account operation'),
        };
        $this->save($actor, $account, $input, true, $permission);
    }

    public function setActiveScoped(User $actor, User $account, bool $active): void
    {
        $this->setActive($actor, $account, $active, Permission::UPDATE_CLINIC_USER_STATUS_SCOPED);
    }
}
