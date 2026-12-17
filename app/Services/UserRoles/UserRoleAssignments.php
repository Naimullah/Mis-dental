<?php

namespace App\Services\UserRoles;

use App\Models\Permissions\Permission;
use App\Models\Roles\Role;
use App\Models\Users\User;
use App\Services\Access\PlatformAccess;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class UserRoleAssignments
{
    /** @param array<string, mixed> $input */
    public function grant(User $actor, array $input): void
    {
        $this->change($actor, $input, grant: true);
    }

    /** @param array<string, mixed> $input */
    public function revoke(User $actor, array $input): void
    {
        $this->change($actor, $input, grant: false);
    }

    /** @param array<string, mixed> $input */
    private function change(User $actor, array $input, bool $grant): void
    {
        Gate::forUser($actor)->authorize(Permission::MANAGE_USER_ROLES);

        $data = Validator::make($input, [
            'user_id' => ['required', 'integer', 'min:1'],
            'role_id' => ['required', 'integer', 'min:1'],
            'clinic_id' => ['missing'],
            'branch_id' => ['missing'],
            'scope' => ['missing'],
            'assigned_by' => ['missing'],
            'assigned_at' => ['missing'],
        ])->validate();

        $userId = (int) $data['user_id'];
        $roleId = (int) $data['role_id'];

        DB::transaction(function () use ($actor, $userId, $roleId, $grant): void {
            $users = User::query()->whereKey([$actor->id, $userId])->orderBy('id')
                ->lockForUpdate()->get()->keyBy('id');
            $currentActor = $users->get($actor->id);
            abort_unless($currentActor instanceof User, 403);
            Gate::forUser($currentActor)->authorize(Permission::MANAGE_USER_ROLES);

            $user = $users->get($userId);
            if (! $user instanceof User || $user->scope !== 'platform' || ($grant && ! $user->is_active)) {
                throw ValidationException::withMessages(['user_id' => $grant
                    ? __('Choose an active platform user.')
                    : __('Choose a platform user.')]);
            }
            abort_if($user->is($currentActor) || $userId === config('role-permissions.owner_user_id'), 403);

            $role = Role::query()->where('scope', 'platform')->whereNull('clinic_id')->find($roleId);
            if (! $role instanceof Role) {
                throw ValidationException::withMessages(['role_id' => __('Choose a platform role.')]);
            }

            if ($grant && $role->code === 'local_super_admin') {
                abort_unless($role->is_system && $userId === PlatformAccess::localAdminId()
                    && $currentActor->id === config('role-permissions.owner_user_id'), 403);
            }

            $now = now();
            if ($grant) {
                if ($user->roles()->whereKey($roleId)->exists()) {
                    return;
                }
                $user->roles()->attach($roleId, ['assigned_by' => $currentActor->id, 'assigned_at' => $now]);
            } elseif ($user->roles()->detach($roleId) === 0) {
                return;
            }

            DB::table('user_role_events')->insert([
                'user_id' => $userId,
                'role_id' => $roleId,
                'actor_id' => $currentActor->id,
                'action' => $grant ? 'granted' : 'revoked',
                'occurred_at' => $now,
            ]);
            app(AuditTrail::class)->record($grant ? 'role.granted' : 'role.revoked', 'user_role', "$userId:$roleId", $currentActor);
        }, attempts: 3);
    }
}
