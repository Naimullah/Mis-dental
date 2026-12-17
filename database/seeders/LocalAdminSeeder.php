<?php

namespace Database\Seeders;

use App\Models\Permissions\Permission;
use App\Models\Roles\Role;
use App\Models\Users\User;
use App\Services\Access\PlatformAccess;
use App\Services\Roles\RoleCatalog;
use App\Services\Audit\AuditTrail;
use App\Services\UserRoles\UserRoleAssignments;
use App\Services\Users\PlatformAccounts;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class LocalAdminSeeder extends Seeder
{
    public function run(PlatformAccounts $accounts, UserRoleAssignments $assignments): void
    {
        $path = realpath(database_path('database.sqlite'));
        $database = DB::connection()->getDatabaseName();
        $local = app()->environment('local') && $path !== false && $path === realpath($database);
        $inMemory = app()->environment('testing') && $database === ':memory:';
        if (DB::connection()->getDriverName() !== 'sqlite' || (! $local && ! $inMemory)) {
            throw new RuntimeException('This administrator is for the local SQLite database only.');
        }

        DB::transaction(function () use ($accounts, $assignments): void {
            app(RoleCatalog::class)->sync(true);
            $owner = User::query()->where('scope', 'platform')->where('is_active', true)
                ->findOrFail(config('role-permissions.owner_user_id'));
            $role = Role::query()->system()->whereNull('clinic_id')
                ->where(['scope' => 'platform', 'code' => 'platform_admin'])->sole();
            $email = 'admin@admin.com';
            $matches = User::query()->whereRaw('LOWER(username) = ?', ['admin'])
                ->orWhereRaw('LOWER(email) = ?', [$email])->lockForUpdate()->get();
            if ($matches->isNotEmpty()) {
                $user = $matches->sole();
                if ($user->username !== 'admin' || $user->email !== $email || ! $user->is_active
                    || $user->scope !== 'platform' || ! $user->roles()->whereKey($role->id)->exists()) {
                    throw new RuntimeException('Conflicting account or role. No changes made.');
                }
            } else {
                $user = new User;
                $password = config('admin-seeders.local_admin_password');
                $accounts->save($owner, $user, [
                    'name' => 'Admin', 'username' => 'admin', 'email' => $email, 'scope' => 'platform',
                    'password' => $password, 'password_confirmation' => $password,
                ], verifyNewEmail: false);
                $assignments->grant($owner, ['user_id' => $user->id, 'role_id' => $role->id]);
            }

            if (PlatformAccess::localAdminId() > 0) {
                if ($user->id !== PlatformAccess::localAdminId()) {
                    throw new RuntimeException('Local administrator ID mismatch.');
                }

                $this->seedSuperAdmin($owner, $user, $assignments);

                return;
            }

            $this->seedLocalRole($user, $owner, $assignments, 'local_admin_management',
                'Local user management and audit', [Permission::MANAGE_USERS, Permission::VIEW_AUDIT_LOGS]);
            $this->seedLocalRole($user, $owner, $assignments, 'local_tenant_viewer', 'Local tenant viewer', [
                Permission::VIEW_CLINICS,
                Permission::VIEW_CLINIC_SUBSCRIPTIONS,
                Permission::VIEW_POSITIONS,
                Permission::VIEW_EMPLOYEES,
                Permission::VIEW_EMPLOYEE_ASSIGNMENTS,
                Permission::VIEW_DENTISTS,
                Permission::VIEW_DENTIST_ASSIGNMENTS,
                Permission::VIEW_DEPARTMENTS,
                Permission::VIEW_CLINIC_SERVICES,
                Permission::VIEW_SUBSCRIPTION_PLANS,
                Permission::VIEW_CLINIC_SETTINGS,
                Permission::VIEW_CLINIC_ADDRESSES,
                Permission::VIEW_BRANCH_ADDRESSES,
                Permission::VIEW_BRANCH_CONTACTS,
                Permission::VIEW_BRANCH_WORKING_HOURS,
                Permission::VIEW_BRANCH_SUPPORTED_LOCALES,
                Permission::VIEW_CLINIC_UI_TRANSLATIONS,
                Permission::VIEW_CLINIC_SUPPORTED_LOCALES,
                Permission::VIEW_BRANCH_SETTINGS,
                Permission::VIEW_BRANCH_TRANSLATIONS,
                Permission::VIEW_BRANCH_CLOSURES,
                Permission::VIEW_BRANCH_LICENSES,
                Permission::VIEW_CLINIC_CONTACTS,
                Permission::VIEW_CLINIC_LICENSES,
                Permission::VIEW_CLINIC_LEGAL_ENTITIES,
                Permission::VIEW_LEGAL_ENTITY_TAX_REGISTRATIONS,
            ]);
        });
    }

    private function seedSuperAdmin(User $owner, User $user, UserRoleAssignments $assignments): void
    {
        $role = Role::query()->system()->whereNull('clinic_id')->where('scope', 'platform')
            ->where('code', 'local_super_admin')->lockForUpdate()->sole();
        if ($role->users()->whereKeyNot($user->id)->exists()) {
            throw new RuntimeException('Unexpected local super administrator assignment.');
        }

        $codes = array_filter(array_column(config('permissions.definitions'), 'code'),
            static fn (string $code): bool => str_starts_with($code, 'platform.'));
        $ids = Permission::query()->whereIn('code', $codes)->pluck('id')->all();
        if ($ids === [] || count($ids) !== count($codes)) {
            throw new RuntimeException('Synchronize the permission catalog before seeding.');
        }
        $existing = $role->permissions()->pluck('permissions.id')->all();
        if (array_diff($existing, $ids)) {
            throw new RuntimeException('Unexpected permissions on the local administrator role.');
        }
        foreach (array_diff($ids, $existing) as $id) {
            $role->permissions()->attach($id);
            app(AuditTrail::class)->record('permission.granted', 'role_permission', "$role->id:$id", source: 'console');
        }
        $assignments->grant($owner, ['user_id' => $user->id, 'role_id' => $role->id]);
    }

    /** @param list<string> $codes */
    private function seedLocalRole(
        User $user, User $owner, UserRoleAssignments $assignments, string $code, string $name, array $codes
    ): void {
        $role = Role::query()->where('code', $code)->whereNull('clinic_id')->lockForUpdate()->first();
        if ($role !== null) {
            if ($role->is_system || $role->scope !== 'platform'
                || ! $user->roles()->whereKey($role->id)->exists()
                || $role->permissions()->pluck('permissions.code')->sort()->values()->all() !== collect($codes)->sort()->values()->all()) {
                throw new RuntimeException('Local role has changed. Existing access preserved.');
            }

            return;
        }

        $role = Role::query()->forceCreate([
            'name' => $name, 'code' => $code,
            'scope' => 'platform', 'clinic_id' => null, 'is_system' => false,
        ]);
        $audit = app(AuditTrail::class);
        $audit->record('role.created', 'role', $role->id, source: 'console');
        foreach ($codes as $permissionCode) {
            $permission = Permission::query()->where('code', $permissionCode)->sole();
            $role->permissions()->attach($permission->id);
            $audit->record('permission.granted', 'role_permission', "$role->id:$permission->id", source: 'console');
        }
        $assignments->grant($owner, ['user_id' => $user->id, 'role_id' => $role->id]);
    }
}
