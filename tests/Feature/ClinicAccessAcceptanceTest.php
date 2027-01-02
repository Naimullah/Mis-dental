<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Roles\Role;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Audit\AuditTrail;
use App\Services\RolePermissions\RolePermissionScopeGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BypassesBranchLifecycle;
use Tests\TestCase;

/** The whole path: a platform owner sets a clinic user up, and that user signs in and is checked. */
class ClinicAccessAcceptanceTest extends TestCase
{
    use BypassesBranchLifecycle;
    use RefreshDatabase;

    private const PERMISSION = 'clinic.schedule.view';

    private User $owner;

    private int $branch;

    private int $second;

    private int $foreign;

    private int $role;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id, 'roles.maintainer_ids' => [(string) $this->owner->id]]);
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->branch = $this->makeBranch(50, 'ONE');
        $this->second = $this->makeBranch(50, 'TWO');
        $this->foreign = $this->makeBranch(51, 'ONE');
        // No clinic-facing screen exists yet, so the gate is exercised on a test-only route.
        Route::middleware(['web', 'auth', 'branch.permission:'.self::PERMISSION])
            ->get('/test/clinics/{clinic}/branches/{branch}', fn () => 'ok');

        $this->actingAs($this->owner)->post('/platform/security/roles', ['code' => 'front_desk', 'name' => 'Front desk', 'scope' => 'clinic', 'clinic_id' => 50]);
        $this->role = Role::query()->where('code', 'front_desk')->value('id');
        // Granting permissions to clinic roles is not an approved workflow yet; the test writes it directly.
        $permission = DB::table('permissions')->insertGetId(['code' => self::PERMISSION, 'description' => 'Test', 'sensitivity' => 'low']);
        DB::table('role_permissions')->insert(['role_id' => $this->role, 'permission_id' => $permission]);
    }

    public function test_new_clinic_role_is_listed_with_its_clinic_for_authorized_users_only(): void
    {
        $this->get('/platform/security/roles?q=front')->assertInertia(fn (Assert $page) => $page
            ->where('roles.total', 1)->where('roleClinics.'.$this->role, 'Test clinic 50')->has('closedClinicRoles', 0));
        DB::table('clinics')->where('id', 50)->update(['status' => 'closed']);
        $this->get('/platform/security/roles?q=front')->assertInertia(fn (Assert $page) => $page->where('closedClinicRoles', [$this->role]));

        $this->actingAs(User::factory()->create(['scope' => 'clinic']))->get('/platform/security/roles')->assertForbidden();
        $this->put("/platform/security/roles/{$this->role}", ['name' => 'Mine'])->assertForbidden();
        $this->actingAs(User::factory()->create())->get('/platform/security/roles')->assertForbidden();
    }

    public function test_permission_workflow_refuses_clinic_roles_and_protected_templates_stay_unchanged(): void
    {
        $guard = new RolePermissionScopeGuard;
        $permission = Permission::query()->forceCreate(['code' => 'platform.test.thing', 'description' => 'Test', 'sensitivity' => 'low']);
        try {
            $guard->assertAllowed(Role::findOrFail($this->role), $permission);
            $this->fail('A clinic role accepted a permission change.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('role_id', $exception->errors());
        }

        $template = DB::table('roles')->insertGetId(['code' => 'dentist', 'name' => 'Dentist', 'scope' => 'clinic', 'is_system' => true]);
        $this->put("/platform/security/roles/{$template}", ['name' => 'Changed'])->assertSessionHasErrors('name');
        $this->delete("/platform/security/roles/{$template}")->assertMethodNotAllowed();
        $this->assertDatabaseHas('roles', ['id' => $template, 'name' => 'Dentist']);
    }

    public function test_clinic_user_signs_in_and_is_limited_to_the_granted_branch_until_revoked(): void
    {
        $user = $this->createClinicUser();
        $membership = $this->grant($user, $this->branch);
        $this->post("{$this->memberships($this->branch)}/{$membership}/roles", ['role_id' => $this->role])->assertSessionHasNoErrors();
        $this->signOut();

        $this->post('/login', ['email' => 'staff', 'password' => 'Str0ng-Passw0rd!'])->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $this->get('/dashboard')->assertOk();
        $this->assertSame([self::PERMISSION], $this->permissions($user, $this->branch));
        $this->assertSame([], $this->permissions($user, $this->second));
        $this->get($this->page(50, $this->branch))->assertOk();
        $this->get($this->page(50, $this->second))->assertForbidden();
        $this->get($this->page(51, $this->foreign))->assertForbidden();
        // A branch asked for under the wrong clinic is not found.
        $this->get($this->page(51, $this->branch))->assertNotFound();
        $this->get('/platform/tenants/clinics')->assertForbidden();
        $this->get($this->memberships($this->branch))->assertForbidden();
        // Nobody can raise their own access over HTTP.
        $this->post("{$this->memberships($this->branch)}/{$membership}/roles", ['role_id' => $this->role])->assertForbidden();
        $this->post($this->memberships($this->second), $this->payload($user))->assertForbidden();
        $this->post('/platform/security/user-roles', ['user_id' => $user->id, 'role_id' => $this->role])->assertForbidden();

        foreach (['suspended' => 403, 'active' => 200, 'revoked' => 403] as $status => $expected) {
            $this->actingAs($this->owner)->patch("{$this->memberships($this->branch)}/{$membership}/status", ['status' => $status])
                ->assertSessionHasNoErrors();
            $this->actingAs($user)->get($this->page(50, $this->branch))->assertStatus($expected);
        }
        $this->assertDatabaseHas('user_branch_roles', ['membership_id' => $membership]);
    }

    public function test_suspended_and_closed_clinics_and_branches_deny_access_over_http(): void
    {
        $this->withoutBranchLifecycleGuard();
        $user = $this->createClinicUser();
        $membership = $this->grant($user, $this->branch);
        $this->post("{$this->memberships($this->branch)}/{$membership}/roles", ['role_id' => $this->role])->assertSessionHasNoErrors();
        $this->actingAs($user)->get($this->page(50, $this->branch))->assertOk();

        // Closing is permanent, so each suspension is checked and undone first.
        foreach ([['clinic_branches', $this->branch], ['clinics', 50]] as [$table, $id]) {
            $original = DB::table($table)->where('id', $id)->value('status');
            DB::table($table)->where('id', $id)->update(['status' => 'suspended']);
            $this->actingAs($user->fresh())->get($this->page(50, $this->branch))->assertForbidden();
            DB::table($table)->where('id', $id)->update(['status' => $original]);
        }
        DB::table('clinic_branches')->where('id', $this->branch)->update(['status' => 'closed']);
        $this->actingAs($user->fresh())->get($this->page(50, $this->branch))->assertForbidden();
        DB::table('clinics')->where('id', 50)->update(['status' => 'closed']);
        $this->actingAs($user->fresh())->get($this->page(50, $this->branch))->assertForbidden();
    }

    public function test_removing_a_role_and_multiple_memberships(): void
    {
        $user = $this->createClinicUser();
        $this->actingAs($user)->get($this->page(50, $this->branch))->assertForbidden();
        $first = $this->grant($user, $this->branch);
        $other = $this->grant($user, $this->second);
        $this->actingAs($this->owner)->post("{$this->memberships($this->branch)}/{$first}/roles", ['role_id' => $this->role]);

        // Each membership carries its own roles.
        $this->assertSame([self::PERMISSION], $this->permissions($user, $this->branch));
        $this->assertSame([], $this->permissions($user, $this->second));
        $this->actingAs($this->owner)->post("{$this->memberships($this->second)}/{$other}/roles", ['role_id' => $this->role]);
        $this->actingAs($this->owner)->delete("{$this->memberships($this->branch)}/{$first}/roles/{$this->role}")->assertSessionHasNoErrors();
        $this->actingAs($user)->get($this->page(50, $this->branch))->assertForbidden();
        $this->get($this->page(50, $this->second))->assertOk();

        // The membership of one branch cannot be reached through another.
        $this->actingAs($this->owner)->patch("{$this->memberships($this->second)}/{$first}/status", ['status' => 'revoked'])->assertNotFound();
        $this->post($this->memberships($this->branch), $this->payload($user))->assertSessionHasErrors('starts_at');
    }

    public function test_inactive_account_cannot_sign_in_and_loses_access(): void
    {
        $user = $this->createClinicUser();
        $membership = $this->grant($user, $this->branch);
        $this->post("{$this->memberships($this->branch)}/{$membership}/roles", ['role_id' => $this->role]);
        $this->patch("/platform/tenants/clinic-users/{$user->id}/status", ['is_active' => false])->assertSessionHasNoErrors();
        $this->assertSame([], $this->permissions($user->fresh(), $this->branch));
        $this->signOut();

        $this->post('/login', ['email' => 'staff', 'password' => 'Str0ng-Passw0rd!']);
        $this->assertGuest();
    }

    public function test_audit_failure_rolls_the_change_back_and_records_are_signed(): void
    {
        $user = $this->createClinicUser();
        $this->grant($user, $this->branch);
        $log = AuditLog::query()->where('action', 'branch.membership_granted')->sole();
        $this->assertTrue(app(AuditTrail::class)->verify($log));

        DB::unprepared("CREATE TRIGGER audit_down BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'Audit storage unavailable'); END");
        $this->actingAs($this->owner)->post($this->memberships($this->second), $this->payload($user))->assertServerError();
        $this->assertDatabaseCount('user_branch_memberships', 1);
    }

    private function createClinicUser(): User
    {
        $this->actingAs($this->owner)->post('/platform/tenants/clinic-users', [
            'username' => 'staff', 'name' => 'Staff', 'email' => 'staff@example.test',
            'password' => 'Str0ng-Passw0rd!', 'password_confirmation' => 'Str0ng-Passw0rd!',
        ])->assertSessionHasNoErrors();

        return User::query()->where('username', 'staff')->sole();
    }

    private function grant(User $user, int $branch): int
    {
        $this->actingAs($this->owner)->post($this->memberships($branch), $this->payload($user))->assertSessionHasNoErrors();

        return DB::table('user_branch_memberships')->where(['user_id' => $user->id, 'branch_id' => $branch])->value('id');
    }

    private function signOut(): void
    {
        auth()->logout();
        $this->flushSession();
    }

    private function payload(User $user): array
    {
        return ['user_id' => $user->id, 'starts_at' => '2000-01-01T00:00', 'ends_at' => null, 'is_primary' => false];
    }

    private function makeBranch(int $clinic, string $code): int
    {
        return DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => $code, 'name' => $code]);
    }

    private function memberships(int $branch): string
    {
        return "/platform/tenants/clinics/50/branches/{$branch}/memberships";
    }

    private function page(int $clinic, int $branch): string
    {
        return "/test/clinics/{$clinic}/branches/{$branch}";
    }

    /** @return list<string> */
    private function permissions(User $user, int $branch): array
    {
        return app(BranchMembershipAccess::class)->permissions($user, ClinicBranch::findOrFail($branch));
    }
}
