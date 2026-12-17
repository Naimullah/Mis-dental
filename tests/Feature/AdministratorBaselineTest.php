<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Roles\Role;
use App\Models\Users\User;
use App\Models\Users\UserBranchMembership;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Access\PlatformAccess;
use App\Services\Audit\AuditTrail;
use App\Services\Permissions\PermissionCatalog;
use App\Services\RolePermissions\AdministratorBaseline;
use App\Services\RolePermissions\RolePermissionAssignmentService;
use App\Services\RolePermissions\RolePermissionRequestService;
use App\Services\RolePermissions\RolePermissionWorkflow;
use App\Services\Roles\RoleCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AdministratorBaselineTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/security/administrator-baseline';

    private string $secret;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->secret = app(Google2FA::class)->generateSecretKey();
        $owner = User::factory()->create([
            'id' => 1, 'two_factor_secret' => Fortify::currentEncrypter()->encrypt($this->secret),
            'two_factor_confirmed_at' => now(),
        ]);
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->actingAs($owner);
        app(PermissionCatalog::class)->sync(true);
        app(RoleCatalog::class)->sync(true);
        $role = Role::query()->where('code', 'platform_admin')->sole();
        foreach ([2, 4] as $id) {
            User::factory()->create(['id' => $id])->roles()->attach($role, [
                'assigned_by' => $owner->id, 'assigned_at' => now(),
            ]);
        }
        DB::table('locales')->insertOrIgnore(['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true]);
        DB::table('clinics')->insert([
            'id' => 1, 'code' => 'KBL', 'name' => 'Disposable clinic', 'facility_type' => 'dental_clinic',
            'ownership_type' => 'private', 'default_locale_code' => 'en',
        ]);
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        DB::table('currencies')->insertOrIgnore(['code' => 'AFN', 'english_name' => 'Afghani', 'minor_units' => 2, 'is_active' => true]);
        $entity = DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => 1, 'country_code' => 'AF', 'legal_name' => 'Disposable legal entity',
            'registration_number' => 'TEST', 'registration_status' => 'registered', 'registered_at' => '2026-01-01',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('clinic_branches')->insert([
            'id' => 1, 'clinic_id' => 1, 'code' => 'MAIN', 'name' => 'Main test branch', 'is_main_branch' => true,
            'country_iso2' => 'AF', 'currency_code' => 'AFN', 'time_zone' => 'Asia/Kabul',
            'default_locale_code' => 'en', 'legal_entity_id' => $entity, 'status' => 'active',
        ]);
        DB::table('clinics')->where('id', 1)->update(['status' => 'active']);
        $this->addClinicAssignee(5, 1, 'clinic_admin');
        $this->addClinicAssignee(6, 2, 'clinic_sub_admin');
    }

    public function test_authenticated_owner_applies_the_exact_baseline_once_and_audits_it(): void
    {
        $this->get(self::URL)->assertOk()->assertSee('2, 4')->assertSee('clinic.genders.view');
        $response = $this->post(self::URL)->assertRedirect();
        if (preg_match('/batch=([a-f0-9-]+)/', (string) $response->headers->get('Location'), $matches) !== 1) {
            $this->fail('Expected the request redirect to identify the approval batch.');
        }
        $batch = $matches[1];
        $this->get(self::URL)->assertOk()->assertSee($batch);
        $this->post(self::URL.'/'.$batch.'/execute')->assertSessionHasErrors('request');
        $this->assertDatabaseCount('role_permissions', 0);
        $this->post(self::URL.'/'.$batch.'/approve', ['password' => 'password'])->assertSessionHasErrors('authenticator_code');
        $this->post(self::URL.'/'.$batch.'/approve', $this->proof())->assertRedirect()->assertSessionHasNoErrors();
        $this->post(self::URL.'/'.$batch.'/execute')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('role_permissions', 42);
        $preview = app(AdministratorBaseline::class)->preview();
        $this->assertSame(['platform_admin' => 26, 'clinic_admin' => 12, 'clinic_sub_admin' => 4], array_map('count', $preview['current']));
        foreach ($preview['matrix'] as $role => $codes) {
            $this->assertEqualsCanonicalizing($codes, $preview['current'][$role]);
        }
        foreach ([2, 4] as $id) {
            $this->assertEqualsCanonicalizing($preview['matrix']['platform_admin'], app(PlatformAccess::class)
                ->permissionCodes(User::query()->findOrFail($id)));
        }
        $branch = ClinicBranch::query()->findOrFail(1);
        foreach ([5 => 12, 6 => 4] as $id => $count) {
            $user = User::query()->findOrFail((int) $id);
            $this->assertCount($count, app(BranchMembershipAccess::class)->permissions($user, $branch));
            $this->assertSame([], app(PlatformAccess::class)->permissionCodes($user));
        }
        $this->assertDatabaseCount('role_permission_change_audits', 42);
        $this->assertDatabaseCount('role_permission_change_requests', 42);
        foreach (AuditLog::query()->whereIn('action', ['permission.granted', 'permission.baseline_applied'])->get() as $event) {
            $this->assertTrue(app(AuditTrail::class)->verify($event));
        }
        $requestAudit = AuditLog::query()->where('action', 'permission.baseline_requested')->sole();
        $change = DB::table('audit_log_changes')->where(['audit_log_id' => $requestAudit->id, 'field' => 'impact_snapshot'])->sole();
        $this->assertTrue(app(AuditTrail::class)->verifyChange((array) $change));
        $snapshot = json_decode($change->new_value, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([2, 4], $snapshot['impact']['platform_users']);
        $this->assertSame([5, 6], array_column($snapshot['impact']['clinic_memberships'], 'user_id'));
        $this->assertSame([1, 2], array_column($snapshot['impact']['clinic_memberships'], 'membership_id'));
        $this->post(self::URL.'/'.$batch.'/execute')->assertSessionHasErrors('baseline');
        $this->assertNull(app(AdministratorBaseline::class)->request());
        $this->assertDatabaseCount('role_permissions', 42);
    }

    public function test_expired_approval_and_changed_impact_block_execution(): void
    {
        $baseline = app(AdministratorBaseline::class);
        $batch = $baseline->request();
        $this->assertNotNull($batch);
        $baseline->approve($batch, ...array_values($this->proof()));
        $user = User::query()->findOrFail(4);
        $user->forceFill(['is_active' => false])->saveOrFail();
        $this->post(self::URL.'/'.$batch.'/execute')->assertSessionHasErrors('baseline');
        $user->forceFill(['is_active' => true])->saveOrFail();
        $this->travel(11)->minutes();
        $this->post(self::URL.'/'.$batch.'/execute')->assertSessionHasErrors('request');
        $this->assertDatabaseCount('role_permissions', 0);
    }

    public function test_standard_workflow_cannot_execute_a_protected_request_and_audit_failure_rolls_back_batch(): void
    {
        $baseline = app(AdministratorBaseline::class);
        $batch = $baseline->request();
        $this->assertNotNull($batch);
        $baseline->approve($batch, ...array_values($this->proof()));
        $row = DB::table('role_permission_change_requests')->orderBy('id')->first();
        foreach ([
            fn () => app(RolePermissionAssignmentService::class)->executeApprovedAssignment((int) $row->id),
            fn () => app(RolePermissionRequestService::class)->requestAssignment((int) $row->role_id, (int) $row->permission_id, 'Protected permission request'),
        ] as $action) {
            try {
                $action();
                $this->fail('The ordinary workflow accepted a protected role.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('role_id', $error->errors());
            }
        }
        DB::unprepared("CREATE TRIGGER fail_baseline_audit BEFORE INSERT ON audit_logs WHEN NEW.action = 'permission.baseline_applied' BEGIN SELECT RAISE(ABORT, 'Audit unavailable'); END");
        try {
            $baseline->execute($batch);
            $this->fail('Expected audit failure.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('Audit unavailable', $error->getMessage());
        }
        $this->assertDatabaseCount('role_permissions', 0);
        $this->assertDatabaseCount('role_permission_change_audits', 0);
        $this->assertSame(42, DB::table('role_permission_change_requests')->where('status', 'approved')->count());
    }

    public function test_other_users_and_owners_without_confirmed_mfa_cannot_request_a_batch(): void
    {
        $owner = User::query()->findOrFail(1);
        $owner->forceFill(['two_factor_confirmed_at' => null])->saveOrFail();
        $this->actingAs($owner)->post(self::URL)->assertForbidden();
        $this->actingAs(User::query()->findOrFail(2))->post(self::URL)->assertForbidden();
        $this->assertDatabaseCount('role_permission_change_requests', 0);
    }

    public function test_unapproved_inactive_platform_assignee_blocks_rollout(): void
    {
        $role = Role::query()->where('code', 'platform_admin')->sole();
        User::factory()->create(['is_active' => false])->roles()->attach($role, [
            'assigned_by' => 1, 'assigned_at' => now(),
        ]);
        $this->post(self::URL)->assertSessionHasErrors('baseline');
        $this->assertDatabaseCount('role_permission_change_requests', 0);
    }

    public function test_legacy_approval_is_preserved_but_cannot_authorize_the_updated_impact(): void
    {
        $baseline = app(AdministratorBaseline::class);
        $batch = $baseline->request();
        $this->assertNotNull($batch);
        $baseline->approve($batch, ...array_values($this->proof()));
        $workflow = app(RolePermissionWorkflow::class);
        foreach ($workflow->requests()->get() as $row) {
            $row->reason = 'Local administrator baseline '.$batch;
            $permission = Permission::query()->findOrFail((int) $row->permission_id);
            $workflow->requests()->where('id', $row->id)->update([
                'reason' => $row->reason, 'request_hash' => $workflow->seal($row, $permission),
            ]);
        }

        $this->post(self::URL.'/'.$batch.'/execute')->assertSessionHasErrors('baseline');
        $this->assertDatabaseCount('role_permissions', 0);
        $this->assertNotNull($baseline->request());
        $this->assertSame(42, $workflow->requests()->where('reason', 'Local administrator baseline '.$batch)->where('status', 'approved')->count());
    }

    public function test_unexpected_clinic_membership_and_changed_membership_status_fail_closed(): void
    {
        $baseline = app(AdministratorBaseline::class);
        $batch = $baseline->request();
        $this->assertNotNull($batch);
        $baseline->approve($batch, ...array_values($this->proof()));
        DB::table('user_branch_memberships')->where('id', 1)->update(['status' => 'suspended']);
        $this->post(self::URL.'/'.$batch.'/execute')->assertSessionHasErrors('baseline');
        DB::table('user_branch_memberships')->where('id', 1)->update(['status' => 'active']);
        $this->addClinicAssignee(7, 3, 'clinic_admin');
        $this->post(self::URL.'/'.$batch.'/execute')->assertSessionHasErrors('baseline');
        $this->assertDatabaseCount('role_permissions', 0);
    }

    public function test_full_platform_grants_require_owner_approval_and_leave_clinic_roles_unchanged(): void
    {
        config(['auth.local_development.admin_baseline_auth_mode' => 'password',
            'role-permissions.local_full_platform_admin_ids' => [2]]);
        $this->post(self::URL)->assertSessionHasErrors('baseline');
        config(['role-permissions.local_full_platform_admin_ids' => [2, 4]]);
        $baseline = app(AdministratorBaseline::class);
        $batch = $baseline->request();
        $this->assertNotNull($batch);
        $this->assertDatabaseCount('role_permissions', 0);
        $baseline->approveWithLocalPassword($batch, 'password');
        $this->post(self::URL.'/'.$batch.'/execute')->assertSessionHasNoErrors();
        $codes = DB::table('permissions')->where('code', 'like', 'platform.%')->pluck('code')->all();
        $this->assertDatabaseCount('role_permissions', count($codes));
        foreach ([2, 4] as $id) {
            $this->assertEqualsCanonicalizing($codes, app(PlatformAccess::class)->permissionCodes(User::findOrFail($id)));
        }
    }

    public function test_explicit_local_password_mode_applies_without_email_or_mfa(): void
    {
        $this->app->detectEnvironment(fn (): string => 'testing');
        config(['auth.local_development.admin_baseline_auth_mode' => 'password']);
        $baseline = app(AdministratorBaseline::class);
        $this->assertTrue($baseline->localPasswordApprovalEnabled());
        $batch = $baseline->request();
        $this->assertNotNull($batch);
        $this->get(self::URL)->assertOk()
            ->assertSee('Local development only')
            ->assertDontSee('Authenticator code');
        $this->post(self::URL.'/'.$batch.'/approve', ['password' => 'wrong-password'])
            ->assertForbidden();
        $this->assertDatabaseCount('role_permissions', 0);
        $this->post(self::URL.'/'.$batch.'/approve', ['password' => 'password'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->post(self::URL.'/'.$batch.'/execute')
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('role_permissions', 42);
        $request = DB::table('role_permission_change_requests')->where('reason', 'like', 'Local administrator baseline local password v1 %')->first();
        $this->assertNotNull($request);
        $this->assertNull($request->owner_mfa_verified_at);
        $this->assertNotNull($request->owner_password_verified_at);
    }

    public function test_production_and_disabled_modes_ignore_local_password_approval(): void
    {
        config(['auth.local_development.admin_baseline_auth_mode' => 'password']);
        $this->app->detectEnvironment(fn (): string => 'production');
        $this->assertFalse(app(AdministratorBaseline::class)->localPasswordApprovalEnabled());
        $this->app->detectEnvironment(fn (): string => 'testing');
    }

    public function test_expired_local_password_confirmation_blocks_execution(): void
    {
        $this->app->detectEnvironment(fn (): string => 'testing');
        config(['auth.local_development.admin_baseline_auth_mode' => 'password']);
        $baseline = app(AdministratorBaseline::class);
        $batch = $baseline->request();
        $this->assertNotNull($batch);
        $baseline->approveWithLocalPassword($batch, 'password');
        $this->travel(181)->minutes();
        $this->post(self::URL.'/'.$batch.'/execute')->assertSessionHasErrors('request');
        $this->assertDatabaseCount('role_permissions', 0);
    }

    private function addClinicAssignee(int $userId, int $membershipId, string $roleCode): void
    {
        User::factory()->create(['id' => $userId, 'scope' => 'clinic']);
        DB::table('user_branch_memberships')->insert([
            'id' => $membershipId, 'user_id' => $userId, 'clinic_id' => 1, 'branch_id' => 1,
            'status' => 'active', 'is_primary' => true, 'starts_at' => UserBranchMembership::stamp(now()->subDay()),
        ]);
        DB::table('user_branch_roles')->insert([
            'membership_id' => $membershipId, 'role_id' => Role::query()->where('code', $roleCode)->sole()->id,
            'assigned_at' => UserBranchMembership::stamp(now()), 'assigned_by' => 1,
        ]);
    }

    /** @return array{password: string, authenticator_code: string} */
    private function proof(): array
    {
        return ['password' => 'password', 'authenticator_code' => app(Google2FA::class)->getCurrentOtp($this->secret)];
    }
}
