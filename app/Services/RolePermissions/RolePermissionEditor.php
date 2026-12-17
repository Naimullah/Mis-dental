<?php

namespace App\Services\RolePermissions;

use App\Models\Permissions\Permission;
use App\Models\Roles\Role;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Direct, checklist-style editing of the permissions of any role (custom or system).
 *
 * This replaces the owner-approved change-request workflow for custom roles, so it is switched
 * by role-permissions.direct_edit (on in the local environment, off elsewhere unless enabled).
 * System roles are editable too, but they are shared templates: a change applies to every clinic
 * that uses the role. A clinic role may only hold clinic.* permissions. Every grant and revoke is written to the audit log.
 */
final class RolePermissionEditor
{
    public function __construct(private readonly AuditTrail $audit) {}

    public static function enabled(): bool
    {
        return (bool) config('role-permissions.direct_edit', false);
    }

    /** Why a role cannot be edited this way, or null when it can. */
    public function blocker(Role $role): ?string
    {
        return match (true) {
            ! self::enabled() => __('Direct permission editing is disabled in this environment.'),
            $role->clinic_id !== null && DB::table('clinics')->where('id', $role->clinic_id)->where('status', 'closed')->exists() => __('A closed clinic cannot be changed.'),
            default => null,
        };
    }

    /** Permissions a role of this scope may hold. */
    public function catalog(Role $role): Collection
    {
        return DB::table('permissions')->whereNull('deleted_at')
            ->when($role->scope === 'clinic', fn ($query) => $query->where('code', 'like', 'clinic.%'))
            ->orderBy('code')->get(['id', 'code', 'description', 'sensitivity']);
    }

    /**
     * Make the role hold exactly $codes.
     *
     * @param  list<string>  $codes
     * @return array{granted: list<string>, revoked: list<string>}
     */
    public function sync(User $actor, int $roleId, array $codes): array
    {
        return DB::transaction(function () use ($actor, $roleId, $codes): array {
            abort_unless(Gate::forUser($actor)->allows(Permission::UPDATE_ROLES), 403);

            $role = Role::query()->lockForUpdate()->findOrFail($roleId);
            if (($reason = $this->blocker($role)) !== null) {
                throw ValidationException::withMessages(['permissions' => $reason]);
            }

            $catalog = $this->catalog($role)->pluck('id', 'code');
            $codes = array_values(array_unique($codes));
            $unknown = array_values(array_diff($codes, $catalog->keys()->all()));
            if ($unknown !== []) {
                throw ValidationException::withMessages([
                    'permissions' => __('These permissions cannot be assigned to this role: :codes', ['codes' => implode(', ', $unknown)]),
                ]);
            }

            $wanted = collect($codes)->mapWithKeys(fn (string $code): array => [$code => $catalog[$code]]);
            $current = DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
                ->where('role_permissions.role_id', $role->id)->pluck('permissions.id', 'permissions.code');

            $grant = $wanted->diffKeys($current);
            $revoke = $current->diffKeys($wanted);

            foreach ($grant as $permissionId) {
                DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission_id' => $permissionId]);
                $this->audit->record('permission.granted', 'role_permission', "{$role->id}:{$permissionId}", $actor, clinicId: $role->clinic_id);
            }
            foreach ($revoke as $permissionId) {
                DB::table('role_permissions')->where(['role_id' => $role->id, 'permission_id' => $permissionId])->delete();
                $this->audit->record('permission.revoked', 'role_permission', "{$role->id}:{$permissionId}", $actor, clinicId: $role->clinic_id);
            }

            return ['granted' => $grant->keys()->values()->all(), 'revoked' => $revoke->keys()->values()->all()];
        }, 3);
    }
}
