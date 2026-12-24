<?php

namespace Tests\Feature;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Roles\Role;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Permissions\PermissionCatalog;
use App\Services\Roles\RoleCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClinicScopedUserManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionCatalog::class)->sync(true);
        app(RoleCatalog::class)->sync(true);
        User::factory()->create(['id' => 1, 'scope' => 'platform']);
        DB::table('locales')->insertOrIgnore([
            'code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true,
        ]);

        DB::table('countries')->insertOrIgnore([
            'iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true,
        ]);
        DB::table('currencies')->insertOrIgnore([
            'code' => 'AFN', 'english_name' => 'Afghani', 'minor_units' => 2, 'is_active' => true,
        ]);
        DB::table('clinics')->insert([
            'id' => 1, 'code' => 'KBL', 'name' => 'Khan Hospital', 'facility_type' => 'dental_clinic',
            'ownership_type' => 'private', 'default_locale_code' => 'en', 'status' => 'active',
        ]);
        $entity = DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => 1, 'country_code' => 'AF', 'legal_name' => 'Khan Hospital',
            'registration_number' => '2555', 'registration_status' => 'registered',
            'registered_at' => '2026-11-09', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('clinic_branches')->insert([
            'id' => 1, 'clinic_id' => 1, 'code' => 'MAIN', 'name' => 'Main',
            'is_main_branch' => true, 'status' => 'active', 'legal_entity_id' => $entity,
            'country_iso2' => 'AF', 'currency_code' => 'AFN', 'time_zone' => 'Asia/Kabul',
            'default_locale_code' => 'en',
        ]);

        $this->assign(5, 1, 'clinic_admin', [
            Permission::VIEW_CLINIC_DASHBOARD,
            Permission::VIEW_CLINIC_USERS_SCOPED,
            Permission::CREATE_CLINIC_USERS_SCOPED,
            Permission::UPDATE_CLINIC_USERS_SCOPED,
            Permission::UPDATE_CLINIC_USER_STATUS_SCOPED,
            Permission::VIEW_CLINIC_BRANCHES_SCOPED,
            Permission::VIEW_CLINIC_MEMBERSHIPS_SCOPED,
            Permission::MANAGE_CLINIC_MEMBERSHIPS_SCOPED,
            Permission::VIEW_CLINIC_SETTINGS_SCOPED,
            Permission::UPDATE_CLINIC_SETTINGS_SCOPED,
            Permission::VIEW_BRANCH_GENDERS,
        ]);
        $this->assign(6, 2, 'clinic_sub_admin', [
            Permission::VIEW_CLINIC_DASHBOARD,
            Permission::VIEW_CLINIC_BRANCH_DASHBOARD,
            Permission::VIEW_CLINIC_USERS_SCOPED,
            Permission::VIEW_CLINIC_MEMBERSHIPS_SCOPED,
            Permission::VIEW_BRANCH_GENDERS,
        ]);
    }

    public function test_clinic_super_admin_is_listed_in_clinic_users(): void
    {
        $super = User::query()->findOrFail(5);
        $branch = ClinicBranch::query()->findOrFail(1);
        $permissions = app(BranchMembershipAccess::class)->permissions($super, $branch);
        $this->assertContains(Permission::VIEW_CLINIC_USERS_SCOPED, $permissions);

        $this->actingAs($super)
            ->get('/clinic/1/users')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('platform/tenants/clinic-users/index')
                ->has('accounts.data', 2)
                ->has('accounts.data.0.memberships', 1)
                ->where('accounts.data.0.memberships.0.branch_code', 'MAIN')
                ->where('accounts.data.0.memberships.0.memberships_url', '/clinic/1/branches/1/memberships')
                ->where('accounts.data.0.memberships.0.roles_url', '/clinic/1/branches/1/memberships/1/roles'));
    }

    public function test_clinic_super_and_sub_admin_have_their_scoped_routes(): void
    {
        $this->actingAs(User::query()->findOrFail(5))
            ->get('/clinic/1/dashboard')->assertOk()->assertInertia(fn ($page) => $page
            ->where('clinicContext.clinic_id', 1)
            ->where('clinicContext.branch_id', 1));
        $this->actingAs(User::query()->findOrFail(5))
            ->get('/clinic/1/users')->assertOk();
        $this->actingAs(User::query()->findOrFail(6))
            ->get('/clinic/1/branches/1/dashboard')->assertOk()->assertInertia(fn ($page) => $page
            ->where('clinicContext.clinic_id', 1)
            ->where('clinicContext.branch_id', 1));
        $this->actingAs(User::query()->findOrFail(6))
            ->get('/clinic/1/dashboard')->assertOk();
        $this->actingAs(User::query()->findOrFail(6))
            ->get('/clinic/1/branches/1/users')->assertOk()->assertInertia(fn ($page) => $page
            ->has('accounts.data.0.memberships', 1)
            ->where('accounts.data.0.memberships.0.branch_code', 'MAIN'));
    }

    public function test_platform_route_and_cross_scope_remain_denied(): void
    {
        $this->actingAs(User::query()->findOrFail(5))
            ->get('/platform/security/users')->assertForbidden();
        $this->actingAs(User::query()->findOrFail(6))
            ->get('/clinic/1/users')->assertInertia(fn ($page) => $page->where('canManage', false));
        $this->actingAs(User::query()->findOrFail(5))
            ->get('/clinic/999/users')->assertStatus(404);
        $this->actingAs(User::query()->findOrFail(5))
            ->get('/clinic/1/users/6')->assertOk();
        $this->actingAs(User::query()->findOrFail(6))
            ->get('/clinic/1/branches/1/users/5')->assertOk();
    }

    /** @param list<string> $permissions */
    private function assign(int $userId, int $membershipId, string $roleCode, array $permissions): void
    {
        User::factory()->create([
            'id' => $userId,
            'scope' => 'clinic',
            'name' => "Clinic user {$userId}",
        ]);
        $membership = DB::table('user_branch_memberships')->insertGetId([
            'id' => $membershipId, 'user_id' => $userId, 'clinic_id' => 1, 'branch_id' => 1,
            'status' => 'active', 'is_primary' => true, 'starts_at' => now()->subDay(),
        ]);
        $role = Role::query()->where('code', $roleCode)->where('scope', 'clinic')->sole();
        DB::table('user_branch_roles')->insert([
            'membership_id' => $membership, 'role_id' => $role->id,
            'assigned_at' => now(), 'assigned_by' => 1,
        ]);
        foreach ($permissions as $code) {
            $permissionId = DB::table('permissions')->where('code', $code)->value('id');
            $this->assertNotNull($permissionId);
            DB::table('role_permissions')->insertOrIgnore([
                'role_id' => $role->id, 'permission_id' => $permissionId,
            ]);
        }
    }
}
