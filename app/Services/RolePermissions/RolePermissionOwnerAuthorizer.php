<?php

namespace App\Services\RolePermissions;

use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;

final class RolePermissionOwnerAuthorizer
{
    private const MANAGE_PERMISSION =
        'platform.role-permissions.manage';

    /**
     * Authorize the authenticated platform owner.
     *
     * Uses the centralized Laravel Gate.
     */
    public function authorize(): User
    {
        $actor = Auth::guard('web')->user();

        if (! $actor instanceof User) {
            throw new AuthorizationException(
                'Role-permission owner authorization denied.'
            );
        }

        // Check the dedicated P03.05 authorization gate.
        $actor = User::query()->find($actor->id);
        if ($actor === null || ! Gate::forUser($actor)->allows(
            self::MANAGE_PERMISSION
        )) {
            throw new AuthorizationException(
                'Role-permission owner authorization denied.'
            );
        }

        return $actor;
    }

    /**
     * Confirm the owner's password.
     *
     * Does not approve a request or modify permissions.
     */
    public function confirmPassword(
        #[SensitiveParameter] string $password
    ): User {
        $owner = $this->authorize();

        $key = 'role-permissions:owner-password:'
            .$owner->getAuthIdentifier();

        // Maximum 5 failed attempts in 10 minutes.
        if (RateLimiter::hit($key, 600) > 5) {
            app(AuditTrail::class)->record('auth.owner_confirmation', 'user', $owner->id, $owner, 'failure', 'auth');
            throw new AuthorizationException(
                'Too many password attempts. Try again later.'
            );
        }

        if (
            $password === '' ||
            ! Hash::check(
                $password,
                (string) $owner->getAuthPassword()
            )
        ) {
            app(AuditTrail::class)->record('auth.owner_confirmation', 'user', $owner->id, $owner, 'failure', 'auth');

            throw new AuthorizationException(
                'Owner password verification failed.'
            );
        }

        RateLimiter::clear($key);

        return $owner;
    }
}
