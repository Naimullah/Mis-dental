<?php

namespace App\Policies;

use App\Models\Permissions\Permission;
use App\Models\Users\User;

/** Account maintenance. Platform and clinic accounts have separate permissions; default is deny. */
class UserPolicy
{
    public function viewAny(User $actor, string $scope): bool
    {
        return match ($scope) {
            'platform' => $actor->can(Permission::MANAGE_USERS),
            'clinic' => $actor->can(Permission::VIEW_CLINIC_USERS),
            default => false,
        };
    }

    public function create(User $actor, string $scope): bool
    {
        return $this->maintains($actor, $scope);
    }

    public function update(User $actor, User $account, string $scope): bool
    {
        // The account's own scope is checked by the service, which answers 404.
        return $this->maintains($actor, $scope);
    }

    private function maintains(User $actor, string $scope): bool
    {
        return match ($scope) {
            'platform' => $actor->can(Permission::MANAGE_USERS),
            'clinic' => $actor->can(Permission::MANAGE_CLINIC_USERS),
            default => false,
        };
    }
}
