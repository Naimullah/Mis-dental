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
                    if ($pattern !== $code && in_array($code, [
                        Permission::EXPORT_COUNTRIES,
                        Permission::VIEW_TOOTH_SURFACES,
                        Permission::CREATE_TOOTH_SURFACES,
                        Permission::UPDATE_TOOTH_SURFACES,
                        Permission::MANAGE_SURFACE_TRANSLATIONS,
                        Permission::MANAGE_TEETH,
                        Permission::CREATE_TOOTH_MAPPINGS,
                        Permission::CREATE_PATIENT_DOCUMENTS, Permission::UPDATE_PATIENT_DOCUMENTS,
                        Permission::VIEW_PATIENT_REVIEWS, Permission::CREATE_PATIENT_REVIEWS, Permission::UPDATE_PATIENT_REVIEWS,
                        Permission::DELETE_PATIENT_REVIEWS, Permission::RESTORE_PATIENT_REVIEWS, Permission::MODERATE_PATIENT_REVIEWS,
                        Permission::VIEW_PATIENT_DUPLICATE_REVIEWS, Permission::CREATE_PATIENT_DUPLICATE_REVIEWS,
                        Permission::UPDATE_PATIENT_DUPLICATE_REVIEWS,
                        Permission::VIEW_PRESCRIPTION_ITEMS, Permission::CREATE_PRESCRIPTION_ITEMS, Permission::UPDATE_PRESCRIPTION_ITEMS,
                        Permission::VIEW_PRESCRIPTION_SAFETY_REVIEWS, Permission::CREATE_PRESCRIPTION_SAFETY_REVIEWS,
                        Permission::VIEW_MEDICINES, Permission::CREATE_MEDICINES, Permission::UPDATE_MEDICINES,
                        Permission::DELETE_MEDICINES, Permission::RESTORE_MEDICINES, Permission::VIEW_BRANCH_MEDICINES,
                        Permission::VIEW_INGREDIENTS, Permission::CREATE_INGREDIENTS, Permission::UPDATE_INGREDIENTS,
                        Permission::DELETE_INGREDIENTS, Permission::RESTORE_INGREDIENTS, Permission::VIEW_BRANCH_INGREDIENTS,
                        Permission::VIEW_MEDICINE_INGREDIENTS, Permission::CREATE_MEDICINE_INGREDIENTS, Permission::UPDATE_MEDICINE_INGREDIENTS,
                        Permission::VIEW_NOTIFICATION_TEMPLATES, Permission::CREATE_NOTIFICATION_TEMPLATES,
                        Permission::UPDATE_NOTIFICATION_TEMPLATES, Permission::ARCHIVE_NOTIFICATION_TEMPLATES,
                        Permission::RESTORE_NOTIFICATION_TEMPLATES,
                        Permission::VIEW_NOTIFICATION_DELIVERIES, Permission::CREATE_NOTIFICATION_DELIVERIES, Permission::UPDATE_NOTIFICATION_DELIVERIES,
                        Permission::VIEW_TUTORIAL_STEPS, Permission::CREATE_TUTORIAL_STEPS, Permission::UPDATE_TUTORIAL_STEPS,
                        Permission::VIEW_TUTORIAL_STEP_TRANSLATIONS, Permission::CREATE_TUTORIAL_STEP_TRANSLATIONS, Permission::UPDATE_TUTORIAL_STEP_TRANSLATIONS,
                        Permission::ARCHIVE_TUTORIAL_STEPS, Permission::RESTORE_TUTORIAL_STEPS,
                        Permission::VIEW_TUTORIAL_PROGRESS, Permission::CREATE_TUTORIAL_PROGRESS, Permission::UPDATE_TUTORIAL_PROGRESS,
                        Permission::ARCHIVE_TUTORIAL_PROGRESS, Permission::RESTORE_TUTORIAL_PROGRESS,
                        Permission::CREATE_ANNOUNCEMENT_POSTS, Permission::UPDATE_ANNOUNCEMENT_POSTS,
                        Permission::VIEW_ANNOUNCEMENT_TRANSLATIONS, Permission::CREATE_ANNOUNCEMENT_TRANSLATIONS,
                        Permission::UPDATE_ANNOUNCEMENT_TRANSLATIONS, Permission::REMOVE_ANNOUNCEMENT_TRANSLATIONS,
                        Permission::RESTORE_ANNOUNCEMENT_TRANSLATIONS,
                        Permission::VIEW_SUBSCRIPTION_PAYMENTS, Permission::CREATE_SUBSCRIPTION_PAYMENTS, Permission::UPDATE_SUBSCRIPTION_PAYMENTS,
                        Permission::VIEW_PATIENT_BRANCH_REQUEST_EVENTS,
                        Permission::REMOVE_MEDICINE_INGREDIENTS, Permission::RESTORE_MEDICINE_INGREDIENTS, Permission::VIEW_BRANCH_MEDICINE_INGREDIENTS,
                        Permission::VIEW_CLINICAL_PATIENT_DOCUMENTS,
                        Permission::CREATE_CLINICAL_PATIENT_DOCUMENTS,
                        Permission::UPDATE_CLINICAL_PATIENT_DOCUMENTS,
                        Permission::DOWNLOAD_CLINICAL_PATIENT_DOCUMENTS,
                        Permission::DOWNLOAD_HISTORICAL_CLINICAL_PATIENT_DOCUMENTS,
                        Permission::VIEW_PATIENT_DOCUMENT_TEETH, Permission::CREATE_PATIENT_DOCUMENT_TEETH, Permission::UPDATE_PATIENT_DOCUMENT_TEETH,
                        Permission::UPDATE_PRESCRIPTION_SAFETY_REVIEWS, Permission::OVERRIDE_PRESCRIPTION_SAFETY_REVIEWS,
                        Permission::VIEW_PRESCRIPTIONS, Permission::CREATE_PRESCRIPTIONS, Permission::UPDATE_PRESCRIPTIONS,
                        Permission::SIGN_PRESCRIPTIONS, Permission::CANCEL_PRESCRIPTIONS, Permission::PRINT_PRESCRIPTIONS,
                        Permission::VIEW_PATIENT_TOOTH_EVENTS, Permission::CREATE_PATIENT_TOOTH_EVENTS,
                    ], true)) {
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
