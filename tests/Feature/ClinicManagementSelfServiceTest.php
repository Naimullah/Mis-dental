<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use App\Services\Roles\RoleCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ClinicManagementSelfServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $platformActor;

    private int $branch;

    private int $membership;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        app(PermissionCatalog::class)->sync(true);
        app(RoleCatalog::class)->sync(true);
        $this->ensureClinic(50);
        DB::table('countries')->insertOrIgnore([
            'iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true,
        ]);
        DB::table('currencies')->insertOrIgnore([
            'code' => 'AFN', 'english_name' => 'Afghani', 'minor_units' => 2, 'is_active' => true,
        ]);
        DB::table('clinics')->where('id', 50)->update(['status' => 'active']);
        $entity = DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => 50, 'country_code' => 'AF', 'legal_name' => 'Test Clinic Ltd',
            'registration_number' => 'TEST-50', 'registration_status' => 'registered',
            'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->branch = DB::table('clinic_branches')->insertGetId([
            'clinic_id' => 50, 'code' => 'MAIN', 'name' => 'Main', 'status' => 'active',
            'time_zone' => 'Asia/Kabul', 'is_main_branch' => true, 'country_iso2' => 'AF',
            'currency_code' => 'AFN', 'default_locale_code' => 'en', 'legal_entity_id' => $entity,
        ]);
        $this->platformActor = User::factory()->create(['scope' => 'platform']);
        $this->admin = User::factory()->create(['scope' => 'clinic']);
        $this->membership = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => 50, 'branch_id' => $this->branch, 'user_id' => $this->admin->id,
            'status' => 'active', 'starts_at' => now()->utc()->subDay()->format('Y-m-d H:i:s'), 'is_primary' => true,
        ]);
        $adminRole = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        DB::table('user_branch_roles')->insert([
            'membership_id' => $this->membership, 'role_id' => $adminRole, 'assigned_by' => $this->platformActor->id, 'assigned_at' => now(),
        ]);
        foreach ([
            Permission::VIEW_CLINIC_BRANCHES_SCOPED,
            Permission::VIEW_CLINIC_MEMBERSHIPS_SCOPED,
            Permission::MANAGE_CLINIC_MEMBERSHIPS_SCOPED,
            Permission::MANAGE_CLINIC_MEMBERSHIP_ROLES_SCOPED,
            Permission::VIEW_CLINIC_SETTINGS_SCOPED,
            Permission::UPDATE_CLINIC_SETTINGS_SCOPED,
        ] as $permission) {
            DB::table('role_permissions')->insert([
                'role_id' => $adminRole,
                'permission_id' => DB::table('permissions')->where('code', $permission)->value('id'),
            ]);
        }
    }

    public function test_clinic_admin_can_onboard_staff_and_assign_only_approved_non_admin_roles(): void
    {
        $base = "/clinic/50/branches/{$this->branch}/memberships";
        $this->actingAs($this->admin)->get('/clinic/50/branches')
            ->assertInertia(fn ($page) => $page->component('clinic/management/branches')->has('branches', 1));
        $this->get($base)->assertInertia(fn ($page) => $page
            ->component('platform/tenants/clinics/branches/memberships/index')->where('canManage', true));

        $staff = User::factory()->create(['scope' => 'clinic']);
        $this->post($base, [
            'user_id' => $staff->id,
            'starts_at' => now('Asia/Kabul')->subHour()->format('Y-m-d\TH:i'),
            'ends_at' => null,
            'is_primary' => true,
        ])->assertSessionHasNoErrors();
        $staffMembership = DB::table('user_branch_memberships')->where([
            'user_id' => $staff->id, 'clinic_id' => 50, 'branch_id' => $this->branch,
        ])->value('id');
        $this->assertNotNull($staffMembership);

        $rolesUrl = "{$base}/{$staffMembership}/roles";
        $sensitivePermissionId = DB::table('permissions')->where('code', Permission::VIEW_SENSITIVE_PATIENT_DATA)->value('id');
        foreach (['clinic_sub_admin', 'receptionist', 'dentist'] as $sensitiveRole) {
            $roleId = DB::table('roles')->where(['scope' => 'clinic', 'code' => $sensitiveRole])->value('id');
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $sensitivePermissionId]);
        }
        $this->get($rolesUrl)->assertInertia(fn ($page) => $page
            ->component('platform/tenants/clinics/branches/memberships/roles')
            ->where('canManage', true)
            ->where('options', fn ($options) => collect($options)->every(fn ($role) => ! in_array($role['code'], ['clinic_admin', 'clinic_sub_admin', 'receptionist', 'dentist'], true))));
        $financeRole = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'finance_cashier'])->value('id');
        $this->post($rolesUrl, ['role_id' => $financeRole])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('user_branch_roles', ['membership_id' => $staffMembership, 'role_id' => $financeRole]);

        $clinicAdmin = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        $this->post($rolesUrl, ['role_id' => $clinicAdmin])->assertSessionHasErrors('role_id');
        $this->patch("{$base}/{$staffMembership}/status", ['status' => 'suspended'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('user_branch_memberships', ['id' => $staffMembership, 'status' => 'suspended']);
        $this->patch("{$base}/{$staffMembership}/status", ['status' => 'active'])->assertSessionHasNoErrors();
        $this->patch("{$base}/{$this->membership}/status", ['status' => 'revoked'])->assertSessionHasErrors('status');
        $this->assertDatabaseHas('user_branch_memberships', ['id' => $this->membership, 'status' => 'active']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'branch.membership_granted', 'clinic_id' => 50]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'branch.role_assigned', 'clinic_id' => 50]);
    }

    public function test_clinic_admin_access_is_tenant_scoped_and_portal_activation_stays_blocked(): void
    {
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $otherBranch = DB::table('clinic_branches')->insertGetId([
            'clinic_id' => 51, 'code' => 'OTHER', 'name' => 'Other', 'status' => 'draft',
        ]);
        $this->actingAs($this->admin)->get('/clinic/51/branches')->assertForbidden();
        $this->get("/clinic/50/branches/{$otherBranch}/memberships")->assertNotFound();

        $settingsUrl = '/clinic/50/settings';
        $this->get($settingsUrl)->assertInertia(fn ($page) => $page
            ->component('platform/tenants/clinic-settings/show')
            ->where('settingsUrl', $settingsUrl)
            ->where('portalActivationBlocked', true));
        $this->put($settingsUrl, [
            'online_booking_enabled' => true,
            'patient_portal_enabled' => true,
            'appointment_buffer_minutes' => 10,
            'default_dental_numbering_code' => 'universal',
            'default_paper_size' => 'A4',
            'cross_branch_patient_access_enabled' => false,
        ])->assertSessionHasErrors('patient_portal_enabled');
        $this->put($settingsUrl, [
            'online_booking_enabled' => true,
            'patient_portal_enabled' => false,
            'appointment_buffer_minutes' => 10,
            'default_dental_numbering_code' => 'universal',
            'default_paper_size' => 'A4',
            'cross_branch_patient_access_enabled' => false,
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('clinic_settings', [
            'clinic_id' => 50, 'online_booking_enabled' => true, 'patient_portal_enabled' => false,
        ]);
    }

    public function test_non_admin_clinic_user_cannot_use_clinic_management_routes(): void
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $this->actingAs($user)->get('/clinic/50/branches')->assertForbidden();
        $this->get('/clinic/50/settings')->assertForbidden();
        $this->post("/clinic/50/branches/{$this->branch}/memberships", [
            'user_id' => $user->id,
            'starts_at' => now('Asia/Kabul')->format('Y-m-d\TH:i'),
            'is_primary' => false,
        ])->assertForbidden();
    }

    public function test_sub_admin_can_view_clinic_management_without_mutation_access(): void
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $membership = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => 50, 'branch_id' => $this->branch, 'user_id' => $user->id,
            'status' => 'active', 'starts_at' => now()->utc()->subDay()->format('Y-m-d H:i:s'), 'is_primary' => false,
        ]);
        $subAdmin = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_sub_admin'])->value('id');
        DB::table('user_branch_roles')->insert([
            'membership_id' => $membership, 'role_id' => $subAdmin, 'assigned_by' => $this->platformActor->id, 'assigned_at' => now(),
        ]);
        foreach ([
            Permission::VIEW_CLINIC_BRANCHES_SCOPED,
            Permission::VIEW_CLINIC_MEMBERSHIPS_SCOPED,
            Permission::VIEW_CLINIC_SETTINGS_SCOPED,
        ] as $permission) {
            DB::table('role_permissions')->insert([
                'role_id' => $subAdmin,
                'permission_id' => DB::table('permissions')->where('code', $permission)->value('id'),
            ]);
        }

        $this->actingAs($user)->get('/clinic/50/branches')->assertOk();
        $this->get('/clinic/50/settings')->assertInertia(fn ($page) => $page->where('canManage', false));
        $this->get("/clinic/50/branches/{$this->branch}/memberships")
            ->assertInertia(fn ($page) => $page->where('canManage', false));
        $this->put('/clinic/50/settings', [
            'online_booking_enabled' => true,
            'patient_portal_enabled' => false,
            'appointment_buffer_minutes' => 10,
            'default_dental_numbering_code' => 'universal',
            'default_paper_size' => 'A4',
        ])->assertForbidden();
    }
}
