<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Roles\Role;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\RolePermissions\RolePermissionApprovalService;
use App\Services\RolePermissions\RolePermissionAssignmentService;
use App\Services\RolePermissions\RolePermissionRequestService;
use App\Services\Roles\RoleCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/security/audit-logs';

    public function test_authentication_records_outcomes_without_credentials(): void
    {
        $user = User::factory()->create();
        $this->post('/login', ['email' => $user->email, 'password' => 'wrong-secret'])
            ->assertSessionHasErrors('email');
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login', 'result' => 'failure', 'actor_id' => null]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login', 'result' => 'success', 'actor_id' => $user->id]);
        $dump = AuditLog::query()->get()->toJson();
        $this->assertStringNotContainsString($user->email, $dump);
        $this->assertStringNotContainsString('wrong-secret', $dump);
        $this->assertStringNotContainsString($user->password, $dump);
    }

    public function test_platform_security_mutations_are_audited_and_roll_back_if_audit_fails(): void
    {
        $owner = User::factory()->create();
        $target = User::factory()->create();
        config([
            'role-permissions.owner_user_id' => $owner->id,
            'accounts.maintainer_ids' => [(string) $owner->id],
            'permissions.definition_maintainer_ids' => [(string) $owner->id],
        ]);
        app(RoleCatalog::class)->sync(apply: true);
        $role = Role::query()->where('code', 'platform_admin')->firstOrFail();
        $pair = ['user_id' => $target->id, 'role_id' => $role->id];
        $this->actingAs($owner);

        $this->post('/platform/security/user-roles', $pair)->assertSessionHasNoErrors();
        $this->delete('/platform/security/user-roles', $pair)->assertSessionHasNoErrors();
        $this->post('/platform/security/permissions', [
            'code' => 'custom.audit.write', 'description' => 'Audit test', 'sensitivity' => 'low',
        ])->assertSessionHasNoErrors();
        $this->patch("/platform/security/users/{$target->id}/status", ['is_active' => false])->assertSessionHasNoErrors();
        foreach (['role.granted', 'role.revoked', 'permission.created', 'user.deactivated'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => $action, 'actor_id' => $owner->id, 'result' => 'success']);
        }
        $this->patch("/platform/security/users/{$target->id}/status", ['is_active' => true])->assertSessionHasNoErrors();

        DB::unprepared("CREATE TRIGGER reject_test_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'Audit storage unavailable'); END");
        try {
            $this->post('/platform/security/user-roles', $pair)->assertServerError();
            $this->assertDatabaseMissing('user_roles', $pair);
            $this->assertDatabaseCount('user_role_events', 2);
        } finally {
            DB::unprepared('DROP TRIGGER reject_test_audit');
        }
    }

    public function test_login_fails_closed_when_audit_storage_is_unavailable(): void
    {
        $user = User::factory()->create();
        DB::unprepared("CREATE TRIGGER reject_test_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'Audit storage unavailable'); END");
        try {
            $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertServerError();
            $this->assertGuest();
            $this->assertNull($user->fresh()->last_login_at);
        } finally {
            DB::unprepared('DROP TRIGGER reject_test_audit');
        }
    }

    public function test_failed_second_factor_event_is_audited_without_recording_the_secret(): void
    {
        $user = User::factory()->withTwoFactor()->create();
        event(new TwoFactorAuthenticationFailed($user));
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.mfa', 'result' => 'failure', 'entity_id' => (string) $user->id]);
        $this->assertStringNotContainsString($user->two_factor_secret, AuditLog::query()->get()->toJson());
    }

    public function test_permission_approval_workflow_audits_requests_approvals_and_assignments(): void
    {
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->actingAs($owner);
        $role = DB::table('roles')->insertGetId([
            'code' => 'audit_test_role', 'name' => 'Audit test role', 'scope' => 'platform', 'is_system' => false,
        ]);
        $permission = DB::table('permissions')->insertGetId([
            'code' => 'platform.audit_example.read', 'description' => 'Read audit example', 'sensitivity' => 'low',
        ]);
        $requests = app(RolePermissionRequestService::class);
        $approval = app(RolePermissionApprovalService::class);
        $assignments = app(RolePermissionAssignmentService::class);

        $grant = $requests->requestAssignment($role, $permission, 'Approved example reason');
        $approval->approve($grant, 'password');
        $assignments->executeApprovedAssignment($grant);
        $revoke = $requests->requestRevocation($role, $permission, 'Approved example reason');
        $approval->approve($revoke, 'password');
        $assignments->executeApprovedRevocation($revoke);

        $this->assertSame([
            'permission.grant_requested', 'permission.approved', 'permission.granted',
            'permission.revocation_requested', 'permission.approved', 'permission.revoked',
        ], AuditLog::query()->orderBy('id')->pluck('action')->all());
        $this->assertDatabaseCount('role_permission_change_audits', 2);
        $this->assertStringNotContainsString('Approved example reason', AuditLog::query()->get()->toJson());
    }

    public function test_audit_rows_reject_database_mutation_and_signatures_detect_modified_content(): void
    {
        $this->assertCount(11, Schema::getColumnListing('audit_logs'));
        $trail = app(AuditTrail::class);
        $trail->record('user.updated', 'user', 1);
        $log = AuditLog::query()->firstOrFail();
        $this->assertTrue($trail->verify($log));

        $table = DB::table('audit_logs')->where('id', $log->getKey());
        foreach ([
            fn () => $table->update(['action' => 'user.deleted']),
            fn () => $table->delete(),
            fn () => DB::table('audit_logs')->upsert(
                [array_replace($log->getRawOriginal(), ['action' => 'user.deleted'])],
                ['id'],
                ['action'],
            ),
        ] as $mutation) {
            try {
                $mutation();
                $this->fail('Direct audit mutation succeeded.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('append-only', $exception->getMessage());
            }
        }
        $log->setRawAttributes(array_replace($log->getRawOriginal(), ['action' => 'user.deleted']), true);
        $this->assertFalse($trail->verify($log));
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_owner_search_and_filters_never_reveal_clinic_origin_records(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        $clinic = User::factory()->create(['scope' => 'clinic']);
        config(['role-permissions.owner_user_id' => $owner->id]);
        $trail = app(AuditTrail::class);
        $trail->record('user.updated', 'user', 10, $owner, clinicId: 4);
        $trail->record('auth.login', 'user', result: 'failure', source: 'auth');
        $trail->record('user.clinic_event', 'user', 10, $clinic, clinicId: 4);
        $trail->record('user.clinic_event', 'user', 10, $clinic);

        $this->get(self::URL)->assertRedirect(route('login'));
        $this->actingAs($clinic)->get(self::URL.'?clinic_id=4')->assertForbidden();
        $this->actingAs(User::factory()->create())->get(self::URL)->assertForbidden();
        $this->actingAs($owner)->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->component('platform/security/audit-logs/index')
            ->where('logs.total', 2)
            ->where('actions', ['auth.login', 'user.updated'])
            ->where('logs.data.0.integrity_valid', true)
            ->missing('logs.data.0.integrity_hash'));
        $this->get(self::URL.'?clinic_id=4&action=user.updated&q='.$owner->id)
            ->assertInertia(fn (Assert $page) => $page->where('logs.total', 1)->where('logs.data.0.action', 'user.updated'));
        $this->get(self::URL.'?result=failure&sort=action&direction=asc')
            ->assertInertia(fn (Assert $page) => $page->where('logs.total', 1)->where('logs.data.0.result', 'failure'));
        $this->getJson(self::URL.'?sort=integrity_hash')->assertUnprocessable();
        $this->get(self::URL.'/export')->assertNotFound();
    }

    public function test_viewer_paginates_date_filtered_results(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->actingAs($owner);
        $trail = app(AuditTrail::class);
        $this->travelTo(now()->parse('2026-11-26 23:59:59', 'UTC'));
        $trail->record('user.updated', 'user', 99, $owner);
        $this->travelTo(now()->parse('2026-11-27 23:59:59', 'UTC'));
        foreach (range(1, 26) as $id) {
            $trail->record('user.updated', 'user', $id, $owner);
        }
        $this->get(self::URL.'?from=2026-11-27&to=2026-11-27&page=2')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertInertia(fn (Assert $page) => $page
                ->where('logs.total', 26)
                ->where('logs.current_page', 2)
                ->has('logs.data', 1));
    }
}
