<?php

namespace App\Services\RolePermissions;

use App\Models\Permissions\Permission;
use App\Models\Roles\Role;
use Illuminate\Validation\ValidationException;

final class RolePermissionScopeGuard
{
    /**
     * Validate the role and permission scope.
     *
     * Currently supports custom platform roles only.
     * Clinic role permissions remain disabled until
     * clinic membership and tenant isolation exist.
     */
    public function assertAllowed(
        ?Role $role,
        ?Permission $permission
    ): void {
        // Both records must exist.
        if ($role === null || ! $role->exists) {
            throw ValidationException::withMessages([
                'role_id' => 'The selected role is invalid.',
            ]);
        }

        if ($permission === null || ! $permission->exists) {
            throw ValidationException::withMessages([
                'permission_id' => 'The selected permission is invalid.',
            ]);
        }

        // Clinic roles cannot receive or manage
        // platform permissions through this workflow.
        if (
            $role->scope !== 'platform' ||
            $role->clinic_id !== null
        ) {
            throw ValidationException::withMessages([
                'role_id' => 'Clinic role permission changes are not enabled.',
            ]);
        }

        // System role templates are protected.
        if ($role->is_system) {
            throw ValidationException::withMessages([
                'role_id' => 'Protected system role templates cannot be modified.',
            ]);
        }

        // Only platform permissions are allowed
        // for custom platform roles.
        if (
            ! str_starts_with(
                (string) $permission->code,
                'platform.'
            )
        ) {
            throw ValidationException::withMessages([
                'permission_id' => 'Permission scope does not match the role scope.',
            ]);
        }
    }
}
