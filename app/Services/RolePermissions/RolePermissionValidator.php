<?php

namespace App\Services\RolePermissions;

use App\Enums\PermissionSensitivity;
use App\Models\Permissions\Permission;
use App\Models\Roles\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RolePermissionValidator
{
    public function __construct(private readonly RolePermissionScopeGuard $scope) {}

    /**
     * Validate a proposed permission assignment.
     *
     * @return array{0: Role, 1: Permission}
     */
    public function forAssignment(
        int $roleId,
        int $permissionId
    ): array {
        [$role, $permission] = $this->validatePair(
            $roleId,
            $permissionId
        );

        if ($this->assignmentExists($roleId, $permissionId)) {
            throw ValidationException::withMessages([
                'permission_id' => 'This permission is already assigned to the role.',
            ]);
        }

        return [$role, $permission];
    }

    /**
     * Validate a proposed permission revocation.
     *
     * @return array{0: Role, 1: Permission}
     */
    public function forRevocation(
        int $roleId,
        int $permissionId
    ): array {
        [$role, $permission] = $this->validatePair(
            $roleId,
            $permissionId
        );

        if (! $this->assignmentExists($roleId, $permissionId)) {
            throw ValidationException::withMessages([
                'permission_id' => 'This permission is not assigned to the role.',
            ]);
        }

        return [$role, $permission];
    }

    /**
     * Validate the role, permission, scope, and protection rules.
     *
     * @return array{0: Role, 1: Permission}
     */
    private function validatePair(
        int $roleId,
        int $permissionId
    ): array {
        $role = Role::query()->find($roleId);
        $permission = Permission::query()->find($permissionId);

        $this->scope->assertAllowed($role, $permission);
        if ($role === null || $permission === null) {
            throw ValidationException::withMessages([
                'permission_id' => 'The selected role or permission does not exist.',
            ]);
        }

        // No caller-supplied approval flag may bypass this restriction.
        // An authenticated, persisted approval workflow is required.
        if ($permission->sensitivity !== PermissionSensitivity::Low) {
            throw ValidationException::withMessages([
                'permission_id' => 'Sensitive permission changes require an '
                    .'approved authorization workflow.',
            ]);
        }

        return [$role, $permission];
    }

    private function assignmentExists(
        int $roleId,
        int $permissionId
    ): bool {
        return DB::table('role_permissions')
            ->where('role_id', $roleId)
            ->where('permission_id', $permissionId)
            ->exists();
    }
}
