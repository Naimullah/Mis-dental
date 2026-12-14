<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\User;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * P03 role-based access: permissions granted to a user's platform roles open the matching
 * pages, while assignment and grant management stay owner-only and clinic scope never yields
 * platform authority.
 */
class PlatformRoleAccessTest extends TestCase
{
    use RefreshDatabase;

    private int $roleId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();

        app(PermissionCatalog::class)->sync(true);
        $this->roleId = DB::table('roles')->insertGetId([
            'clinic_id' => null, 'code' => 'platform_operator', 'name' => 'Platform operator', 'scope' => 'platform', 'is_system' => false,
        ]);
    }

    public function test_a_granted_permission_opens_its_page_and_nothing_else(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/platform/security/roles')->assertForbidden();

        $this->grant($this->roleId, Permission::MANAGE_ROLES);
        $this->assign($user, $this->roleId);

        $this->get('/platform/security/roles')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('can.manageRoles', true)
            ->where('can.managePlatformUsers', false));
        $this->get('/platform/security/users')->assertForbidden();
        $this->get('/platform/security/permissions')->assertForbidden();
        $this->get('/platform/security/audit-logs')->assertForbidden();
    }

    public function test_each_platform_permission_is_honoured_through_a_role(): void
    {
        config(['master_data.open_access' => false]);
        $pages = [
            Permission::MANAGE_USERS => '/platform/security/users',
            Permission::VIEW_CATALOG => '/platform/security/permissions',
            Permission::VIEW_AUDIT_LOGS => '/platform/security/audit-logs',
            Permission::MANAGE_MASTER_DATA => '/platform/master-data/currencies',
        ];

        foreach ($pages as $permission => $url) {
            $user = User::factory()->create();
            $role = DB::table('roles')->insertGetId([
                'clinic_id' => null, 'code' => 'role_'.substr(md5($permission), 0, 8), 'name' => $permission, 'scope' => 'platform', 'is_system' => false,
            ]);

            $this->actingAs($user)->get($url)->assertForbidden();
            $this->grant($role, $permission);
            $this->assign($user, $role);
            $this->get($url)->assertOk();
        }
    }

    public function test_assignment_and_grant_management_never_come_from_a_role(): void
    {
        $user = User::factory()->create();
        $this->grant($this->roleId, Permission::MANAGE_USER_ROLES);
        $this->assign($user, $this->roleId);
        config(['role-permissions.owner_user_id' => null]);

        $this->actingAs($user)->get('/platform/security/user-roles')->assertForbidden();
        $this->post('/platform/security/user-roles', ['user_id' => $user->id, 'role_id' => $this->roleId])->assertForbidden();
        $this->get('/platform/security/role-permissions')->assertForbidden();
    }

    public function test_clinic_users_and_clinic_roles_never_yield_platform_authority(): void
    {
        $this->grant($this->roleId, Permission::MANAGE_ROLES);
        $clinicUser = User::factory()->create(['scope' => 'clinic']);
        $this->assertRefused(fn () => $this->assign($clinicUser, $this->roleId));
        $this->actingAs($clinicUser)->get('/platform/security/roles')->assertForbidden();

        $this->ensureClinic(5);
        $clinicRole = DB::table('roles')->insertGetId([
            'clinic_id' => 5, 'code' => 'clinic_manager', 'name' => 'Clinic manager', 'scope' => 'clinic', 'is_system' => false,
        ]);
        $this->grant($clinicRole, Permission::MANAGE_ROLES);
        $platformUser = User::factory()->create();
        $this->assertRefused(fn () => $this->assign($platformUser, $clinicRole));
        $this->actingAs($platformUser)->get('/platform/security/roles')->assertForbidden();
    }

    public function test_inactive_users_and_removed_assignments_lose_access_on_the_next_request(): void
    {
        $this->grant($this->roleId, Permission::MANAGE_ROLES);
        $user = User::factory()->create();
        $this->assign($user, $this->roleId);

        $this->actingAs($user)->get('/platform/security/roles')->assertOk();

        DB::table('user_roles')->where(['user_id' => $user->id, 'role_id' => $this->roleId])->delete();
        $this->get('/platform/security/roles')->assertForbidden();

        $this->assign($user, $this->roleId);
        $this->get('/platform/security/roles')->assertOk();
        $user->forceFill(['is_active' => false])->save();
        $this->assertFalse($user->fresh()->can(Permission::MANAGE_ROLES));
    }

    /** Grants directly in the database, even codes the catalog deliberately leaves out. */
    private function grant(int $roleId, string $permission): void
    {
        $permissionId = DB::table('permissions')->where('code', $permission)->value('id')
            ?? DB::table('permissions')->insertGetId(['code' => $permission, 'description' => 'Test only', 'sensitivity' => 'critical']);

        DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => (int) $permissionId]);
    }

    /** The database itself refuses an assignment that mixes platform and clinic scopes. */
    private function assertRefused(callable $write): void
    {
        try {
            DB::transaction($write);
            $this->fail('A mixed-scope assignment was stored.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    private function assign(User $user, int $roleId): void
    {
        DB::table('user_roles')->insert([
            'user_id' => $user->id, 'role_id' => $roleId, 'assigned_by' => null, 'assigned_at' => now(),
        ]);
    }
}
