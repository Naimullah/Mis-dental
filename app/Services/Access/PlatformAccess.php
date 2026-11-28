<?php

namespace App\Services\Access;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Role-based platform access (P03): user → user_roles → roles → role_permissions → permissions.
 *
 * Only active platform-scope users, platform roles without a clinic, and permissions whose
 * code starts with "platform." count. A clinic user, or a clinic role, can therefore never
 * yield platform authority, whatever is stored.
 *
 * Results are remembered for the current request only, so a change to roles or grants takes
 * effect on the next request.
 */
class PlatformAccess
{
    private const CACHE_PREFIX = 'platform_access.';

    public function allows(User $user, string $permission): bool
    {
        return isset($this->codes($user)[$permission]);
    }

    /** @return list<string> */
    public function permissionCodes(User $user): array
    {
        return array_keys($this->codes($user));
    }

    /** Forget what was remembered for this user during the current request. */
    public function forget(User $user): void
    {
        request()->attributes->remove(self::CACHE_PREFIX.$user->getKey());
    }

    /** @return array<string, true> */
    private function codes(User $user): array
    {
        if (! $user->exists || ! $user->is_active || $user->scope !== 'platform') {
            return [];
        }

        $attributes = request()->attributes;
        $key = self::CACHE_PREFIX.$user->getKey();
        if ($attributes->has($key)) {
            /** @var array<string, true> */
            return $attributes->get($key);
        }

        $codes = [];
        $rows = DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->join('role_permissions', 'role_permissions.role_id', '=', 'roles.id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('user_roles.user_id', $user->getKey())
            ->where('roles.scope', 'platform')
            ->whereNull('roles.clinic_id')
            ->where('permissions.code', 'like', 'platform.%')
            ->distinct()
            ->pluck('permissions.code');

        foreach ($rows as $code) {
            $codes[(string) $code] = true;
        }

        $attributes->set($key, $codes);

        return $codes;
    }
}
