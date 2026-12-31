<?php

namespace App\Services\RolePermissions;

use App\Models\Permissions\Permission;
use App\Services\Audit\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Brings role_permissions in line with config/role-permission-matrix.php.
 * Local/operator tool: it bypasses the owner-approved change-request workflow, so it is refused in production.
 */
final class RolePermissionMatrixSync
{
    public function __construct(private readonly AuditTrail $audit) {}

    /** @return array{add: list<string>, remove: list<string>} role:permission pairs */
    public function sync(bool $apply, bool $prune): array
    {
        if (app()->environment('production')) {
            throw ValidationException::withMessages(['environment' => 'Role grants in production must use the owner-approved change-request workflow.']);
        }

        $matrix = config('role-permission-matrix', []);
        $permissions = DB::table('permissions')->whereNull('deleted_at')->pluck('id', 'code')->all();
        $plan = [];
        $errors = [];

        foreach ($matrix as $roleCode => $patterns) {
            $role = DB::table('roles')->where('code', $roleCode)->whereNull('clinic_id')->first();
            if ($role === null) {
                $errors["role.$roleCode"] = "Role {$roleCode} does not exist. Run php artisan roles:sync --apply first.";

                continue;
            }

            $wanted = [];
            foreach ((array) $patterns as $pattern) {
                $matches = array_filter(array_keys($permissions), fn (string $code): bool => $pattern === '*' || fnmatch($pattern, $code));
                if ($matches === []) {
                    $errors["role.$roleCode"] = "Permission {$pattern} matches nothing. Run php artisan permissions:sync --apply first.";

                    continue;
                }
                foreach ($matches as $code) {
                    if ($role->scope === 'clinic' && str_starts_with($code, 'platform.')) {
                        if ($pattern !== '*' && ! str_contains($pattern, '*')) {
                            $errors["role.$roleCode"] = "Clinic role {$roleCode} cannot receive the platform permission {$code}.";
                        }

                        continue; // wildcards silently skip permissions the role's scope cannot hold
                    }
                    // Sensitive patient workflows require explicit grants.
                    if ($pattern !== $code && $code === Permission::VIEW_PATIENT_BRANCH_REQUEST_EVENTS) {
                        continue;
                    }
                    $wanted[$code] = $permissions[$code];
                }
            }

            $current = DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
                ->where('role_permissions.role_id', $role->id)->pluck('permissions.id', 'permissions.code')->all();

            $plan[$roleCode] = [
                'role_id' => $role->id,
                'add' => array_diff_key($wanted, $current),
                'remove' => $prune ? array_diff_key($current, $wanted) : [],
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $changes = ['add' => [], 'remove' => []];
        foreach ($plan as $roleCode => $entry) {
            foreach ($entry['add'] as $code => $id) {
                $changes['add'][] = "{$roleCode}:{$code}";
            }
            foreach ($entry['remove'] as $code => $id) {
                $changes['remove'][] = "{$roleCode}:{$code}";
            }
        }

        if ($apply && ($changes['add'] !== [] || $changes['remove'] !== [])) {
            DB::transaction(function () use ($plan): void {
                foreach ($plan as $entry) {
                    foreach ($entry['add'] as $permissionId) {
                        DB::table('role_permissions')->insert(['role_id' => $entry['role_id'], 'permission_id' => $permissionId]);
                        $this->audit->record('permission.granted', 'role_permission', "{$entry['role_id']}:{$permissionId}", source: 'console');
                    }
                    foreach ($entry['remove'] as $permissionId) {
                        DB::table('role_permissions')->where(['role_id' => $entry['role_id'], 'permission_id' => $permissionId])->delete();
                        $this->audit->record('permission.revoked', 'role_permission', "{$entry['role_id']}:{$permissionId}", source: 'console');
                    }
                }
            });
        }

        return $changes;
    }
}
