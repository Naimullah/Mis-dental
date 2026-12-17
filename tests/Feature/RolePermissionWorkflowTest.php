<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Roles\Role;
use App\Models\Users\User;
use App\Services\RolePermissions\RolePermissionApprovalService;
use App\Services\RolePermissions\RolePermissionAssignmentService;
use App\Services\RolePermissions\RolePermissionChangeReviewService;
use App\Services\RolePermissions\RolePermissionRequestService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RolePermissionWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $role;

    private int $permission;

    private const URL = '/platform/security/role-permissions';

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->actingAs($this->owner);
        $this->role = $this->role('platform', false);
        $this->permission = $this->permission('platform.audit_example.read');
    }

    public function test_review_approval_assignment_and_revocation_have_separate_steps(): void
    {
        $id = $this->request();
        $review = app(RolePermissionChangeReviewService::class);
        $approve = app(RolePermissionApprovalService::class);
        $assign = app(RolePermissionAssignmentService::class);
        $this->assertSame(['platform.audit_example.read'], $review->review($id)['additions']);
        $this->assertSame([], $review->review($id)['removals']);
        $this->assertDatabaseCount('role_permissions', 0);
        $this->invalid(fn () => $assign->executeApprovedAssignment($id));
        $this->invalid(fn () => $this->request());
        $approve->approve($id, 'password');
        $this->invalid(fn () => $approve->approve($id, 'password'));
        $this->invalid(fn () => $this->request());
        $this->invalid(fn () => $assign->executeApprovedRevocation($id));
        $this->assertDatabaseCount('role_permissions', 0);

        $assign->executeApprovedAssignment($id);
        $this->assertTrue(Role::query()->findOrFail($this->role)->permissions()->whereKey($this->permission)->exists());
        $this->assertTrue(Permission::query()->findOrFail($this->permission)->roles()->whereKey($this->role)->exists());
        $this->assertDatabaseHas('role_permission_change_requests', ['id' => $id, 'status' => 'consumed']);
        $this->assertDatabaseHas('role_permission_change_audits', ['change_request_id' => $id, 'was_assigned' => false, 'is_assigned' => true]);
        $this->invalid(fn () => $assign->executeApprovedAssignment($id));
        $this->invalid(fn () => $this->request());

        $revocation = app(RolePermissionRequestService::class)->requestRevocation($this->role, $this->permission, 'Approved revocation reason');
        $this->assertSame(['platform.audit_example.read'], $review->review($revocation)['removals']);
        $approve->approve($revocation, 'password');
        $assign->executeApprovedRevocation($revocation);
        $this->assertSame(['platform.audit_example.read'], $review->review($id)['additions']);
        $this->assertFalse($review->review($id)['before']);
        $this->assertTrue($review->review($id)['after']);
        $this->invalid(fn () => $assign->executeApprovedRevocation($revocation));
        $this->assertDatabaseCount('role_permissions', 0);
        $this->assertDatabaseHas('role_permission_change_audits', ['change_request_id' => $revocation, 'was_assigned' => true, 'is_assigned' => false]);
    }

    public function test_scope_and_reason_are_enforced_in_the_service(): void
    {
        $service = app(RolePermissionRequestService::class);
        foreach ([
            [99999, $this->permission, 'Audit example reason'],
            [$this->role, 99999, 'Audit example reason'],
            [$this->role('platform', true), $this->permission, 'Audit example reason'],
            [$this->role('clinic', true), $this->permission, 'Audit example reason'],
            [$this->role('clinic', false, 12), $this->permission, 'Audit example reason'],
            [$this->role, $this->permission('clinic.test.read'), 'Audit example reason'],
            [$this->role, $this->permission, ''],
        ] as [$role, $permission, $reason]) {
            $this->invalid(fn () => $service->requestAssignment($role, $permission, $reason));
        }
        $this->invalid(fn () => $service->requestRevocation($this->role, $this->permission, 'Audit example reason'));
        $this->assertDatabaseCount('role_permission_change_requests', 0);
    }

    public function test_only_verified_active_configured_owner_can_request_and_password_is_rate_limited(): void
    {
        foreach ([
            User::factory()->create(),
            User::factory()->create(['scope' => 'clinic']),
            User::factory()->unverified()->create(),
            User::factory()->create(['is_active' => false]),
        ] as $index => $actor) {
            if ($index !== 0) {
                config(['role-permissions.owner_user_id' => $actor->id]);
            }
            $this->actingAs($actor);
            $this->denied(fn () => $this->request());
        }
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->actingAs($this->owner);
        $id = $this->request();
        $service = app(RolePermissionApprovalService::class);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->denied(fn () => $service->approve($id, 'wrong-password'));
        }
        $this->denied(fn () => $service->approve($id, 'password'));
        $this->assertDatabaseHas('role_permission_change_requests', ['id' => $id, 'status' => 'pending']);
        $this->assertDatabaseCount('role_permissions', 0);
    }

    public function test_tampered_or_expired_requests_and_missing_evidence_cannot_be_executed(): void
    {
        $approval = app(RolePermissionApprovalService::class);
        $execute = app(RolePermissionAssignmentService::class);
        $request = $this->request();
        $this->requests()->where('id', $request)->update(['reason' => 'Changed without authorization']);
        $this->invalid(fn () => $approval->approve($request, 'password'));
        $this->travel(11)->minutes();

        $request = $this->request();
        $approval->approve($request, 'password');
        $this->requests()->where('id', $request)->update(['owner_password_verified_at' => null]);
        $this->invalid(fn () => $execute->executeApprovedAssignment($request));
        $this->travel(11)->minutes();

        $request = $this->request();
        $this->travel(11)->minutes();
        $this->invalid(fn () => $approval->approve($request, 'password'));
        $request = $this->request();
        $approval->approve($request, 'password');
        $this->travel(11)->minutes();
        $this->invalid(fn () => $execute->executeApprovedAssignment($request));
        $this->assertDatabaseCount('role_permissions', 0);
    }

    public function test_execution_rolls_back_on_association_or_audit_failure_and_audit_rows_cannot_change(): void
    {
        $request = $this->request();
        app(RolePermissionApprovalService::class)->approve($request, 'password');
        $execute = app(RolePermissionAssignmentService::class);
        foreach (['role_permissions', 'role_permission_change_audits', 'audit_logs'] as $table) {
            DB::unprepared("CREATE TRIGGER reject_role_permission_test BEFORE INSERT ON {$table} BEGIN SELECT RAISE(ABORT, 'Rejected test write'); END");
            try {
                $this->databaseRejects(fn () => $execute->executeApprovedAssignment($request));
                $this->assertDatabaseHas('role_permission_change_requests', ['id' => $request, 'status' => 'approved', 'consumed_at' => null]);
                $this->assertDatabaseCount('role_permissions', 0);
                $this->assertDatabaseCount('role_permission_change_audits', 0);
            } finally {
                DB::unprepared('DROP TRIGGER reject_role_permission_test');
            }
        }
        $execute->executeApprovedAssignment($request);
        $audits = DB::table('role_permission_change_audits')->where('change_request_id', $request);
        $this->databaseRejects(fn () => $audits->update(['was_assigned' => true]));
        $this->databaseRejects(fn () => $audits->delete());
        $audit = (array) $audits->first();
        unset($audit['id']);
        $this->databaseRejects(fn () => DB::table('role_permission_change_audits')->insert($audit));
        $this->databaseRejects(fn () => DB::table('role_permissions')->insert(['role_id' => $this->role, 'permission_id' => $this->permission]));
        $this->databaseRejects(fn () => DB::table('role_permissions')->insert(['role_id' => 99999, 'permission_id' => $this->permission]));
    }

    public function test_http_routes_enforce_owner_verification_and_render_the_review_workflow(): void
    {
        $this->withoutVite();
        auth()->forgetGuards();
        $this->postJson(self::URL)->assertUnauthorized();
        $other = User::factory()->create();
        $this->actingAs($other)->postJson(self::URL)->assertForbidden();
        $unverified = User::factory()->unverified()->create();
        config(['role-permissions.owner_user_id' => $unverified->id]);
        $this->actingAs($unverified)->getJson(self::URL)->assertForbidden();
        $this->postJson(self::URL.'/1/execute', ['operation' => 'assign'])->assertForbidden();

        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->actingAs($this->owner);
        $this->get(self::URL.'?role_id='.$this->role.'&assigned=no&sensitivity=critical')->assertInertia(fn (Assert $page) => $page
            ->component('platform/security/role-permissions/index')
            ->where('role.is_system', false)
            ->where('permissions.total', 1)
            ->where('permissions.data.0.assignment_role', null));
        $protected = $this->role('platform', true);
        $this->get(self::URL.'?role_id='.$protected)->assertInertia(fn (Assert $page) => $page->where('role.is_system', true));
        $payload = ['role_id' => $this->role, 'permission_id' => $this->permission, 'operation' => 'assign'];
        $this->postJson(self::URL, $payload)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->post(self::URL, [...$payload, 'reason' => 'Approved example reason'])->assertStatus(303);
        $id = (int) $this->requests()->value('id');
        $review = self::URL.'?role_id='.$this->role.'&change='.$id;
        $this->get($review)->assertInertia(fn (Assert $page) => $page
            ->where('review.status', 'pending')
            ->where('review.additions', ['platform.audit_example.read'])
            ->missing('review.request_hash')
            ->missing('review.owner_password_verified_at'));
        $this->postJson(self::URL."/{$id}/approve?password=only-in-query")->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->postJson(self::URL."/{$id}/approve", ['password' => 'incorrect'])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->from($review)->post(self::URL."/{$id}/approve", ['password' => 'password'])->assertRedirect($review);
        $this->assertDatabaseCount('role_permissions', 0);
        $this->from($review)->post(self::URL."/{$id}/execute", ['operation' => 'assign'])->assertRedirect($review);
        $this->get($review)->assertInertia(fn (Assert $page) => $page
            ->where('review.status', 'consumed')->where('review.current', true)
            ->where('audit.0.change_request_id', $id));
    }

    public function test_expired_requests_leave_the_queue_without_losing_evidence_or_blocking_replacement(): void
    {
        $this->withoutVite();
        $this->freezeSecond();
        $valid = $this->request();
        $expired = (array) $this->requests()->where('id', $valid)->first();
        unset($expired['id']);
        $expired['expires_at'] = now()->format('Y-m-d H:i:s');
        $expired['created_at'] = now()->subMinute()->format('Y-m-d H:i:s');
        for ($i = 0; $i < 50; $i++) {
            $this->requests()->insert(array_replace($expired, ['request_hash' => hash('sha256', "expired-{$i}")]));
        }

        $this->get(self::URL.'?role_id='.$this->role)
            ->assertInertia(fn (Assert $page) => $page->has('requests', 1)->where('requests.0.id', $valid));
        $history = self::URL.'?role_id='.$this->role.'&history_status=expired&history_q=audit_example';
        $this->get($history)->assertInertia(fn (Assert $page) => $page
            ->where('history.total', 50)->has('history.data', 25)
            ->where('history.data.0.id', $valid + 50)->where('history.data.0.expired', true));
        $this->get($history.'&history_page=2')->assertInertia(fn (Assert $page) => $page
            ->where('history.current_page', 2)->where('history.data.0.id', $valid + 25));
        $this->actingAs(User::factory()->create())->getJson($history)->assertForbidden();
        $this->actingAs($this->owner);
        $this->assertDatabaseCount('role_permission_change_requests', 51);
        $this->invalid(fn () => $this->request());

        $this->travel(16)->minutes();
        $replacement = $this->request();
        $this->assertNotSame($valid, $replacement);
        $this->assertDatabaseHas('role_permission_change_requests', ['id' => $valid, 'status' => 'pending']);
        $this->get(self::URL.'?role_id='.$this->role)
            ->assertInertia(fn (Assert $page) => $page->has('requests', 1)->where('requests.0.id', $replacement));
    }

    public function test_refusals_are_signed_and_preserved_after_the_workflow_rejects_changes(): void
    {
        $id = $this->request();
        $other = User::factory()->create();
        $this->actingAs($other)->postJson(self::URL."/{$id}/approve", ['password' => 'password'])->assertForbidden();
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'permission.approval_refused', 'actor_id' => $other->id, 'entity_id' => (string) $id, 'result' => 'failure',
        ]);

        $this->actingAs($this->owner);
        $this->travel(16)->minutes();
        $this->postJson(self::URL."/{$id}/approve", ['password' => 'password'])->assertUnprocessable();
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'permission.request_expired', 'actor_id' => $this->owner->id, 'entity_id' => (string) $id,
        ]);
        $expiredRefusal = DB::table('audit_logs')->where([
            'action' => 'permission.approval_refused', 'actor_id' => $this->owner->id, 'entity_id' => (string) $id,
        ])->sole();
        $this->assertDatabaseHas('audit_log_changes', [
            'audit_log_id' => $expiredRefusal->id, 'field' => 'reason', 'new_value' => 'expired',
        ]);
        $this->postJson(self::URL."/{$id}/execute", ['operation' => 'assign'])->assertUnprocessable();
        foreach (['permission.approval_refused', 'permission.execution_refused'] as $action) {
            $log = \App\Models\Audit\AuditLog::query()->where([
                'action' => $action, 'actor_id' => $this->owner->id, 'entity_id' => (string) $id, 'result' => 'failure',
            ])->sole();
            $this->assertTrue(app(\App\Services\Audit\AuditTrail::class)->verify($log));
        }
        $this->assertDatabaseHas('role_permission_change_requests', ['id' => $id, 'status' => 'pending']);
        $this->assertDatabaseCount('role_permissions', 0);
        $this->assertDatabaseCount('role_permission_change_audits', 0);
    }

    private function request(): int
    {
        return app(RolePermissionRequestService::class)->requestAssignment($this->role, $this->permission, 'Approved example reason');
    }

    private function requests(): Builder
    {
        return DB::table('role_permission_change_requests');
    }

    private function role(string $scope, bool $system, ?int $clinic = null): int
    {
        if ($clinic !== null) {
            $this->ensureClinic($clinic);
        }

        return DB::table('roles')->insertGetId([
            'code' => 'test_role_'.DB::table('roles')->count(), 'name' => 'Test role',
            'scope' => $scope, 'is_system' => $system, 'clinic_id' => $clinic,
        ]);
    }

    private function permission(string $code): int
    {
        return DB::table('permissions')->insertGetId(['code' => $code, 'sensitivity' => 'critical', 'description' => 'Example']);
    }

    private function invalid(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Invalid request succeeded.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
    }

    private function denied(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Unauthorized request succeeded.');
        } catch (AuthorizationException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
    }

    private function databaseRejects(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Database accepted an invalid write.');
        } catch (QueryException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
    }
}
