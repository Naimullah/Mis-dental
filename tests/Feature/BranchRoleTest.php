<?php

namespace Tests\Feature;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BranchRoleTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $staff;

    private int $branch;

    private int $membership;

    private int $role;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->staff = User::factory()->create(['scope' => 'clinic']);
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'ONE', 'name' => 'One']);
        $this->membership = $this->membership();
        $this->role = $this->makeRole('reception', 50);
        $this->url = $this->url($this->membership);
    }

    public function test_assign_resolve_remove_and_audit(): void
    {
        // A clinic role never confers a platform permission, even if one is attached to it.
        $this->grant($this->role, 'clinic.appointments.view');
        $this->grant($this->role, 'platform.everything');
        $this->actingAs($this->owner);

        $this->assertSame([], $this->permissions());
        $this->post($this->url, ['role_id' => $this->role])->assertSessionHasNoErrors();
        $this->post($this->url, ['role_id' => $this->role])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('user_branch_roles', ['membership_id' => $this->membership, 'role_id' => $this->role, 'assigned_by' => $this->owner->id]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'branch.role_assigned')->count());
        $this->assertSame(['clinic.appointments.view'], $this->permissions());

        DB::table('user_branch_memberships')->where('id', $this->membership)->update(['status' => 'suspended']);
        $this->assertSame([], $this->permissions());
        DB::table('user_branch_memberships')->where('id', $this->membership)->update(['status' => 'active']);

        $this->delete("{$this->url}/{$this->role}")->assertSessionHasNoErrors();
        $this->assertDatabaseCount('user_branch_roles', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'branch.role_removed', 'clinic_id' => 50]);
        $this->assertSame([], $this->permissions());
    }

    public function test_revoked_history_is_frozen_and_a_regrant_starts_empty(): void
    {
        $this->grant($this->role, 'clinic.appointments.view');
        $this->actingAs($this->owner)->post($this->url, ['role_id' => $this->role])->assertSessionHasNoErrors();
        DB::table('user_branch_memberships')->where('id', $this->membership)->update(['status' => 'revoked']);

        $this->delete("{$this->url}/{$this->role}")->assertSessionHasErrors('role_id');
        $this->post($this->url, ['role_id' => $this->makeRole('nurse', 50)])->assertSessionHasErrors('role_id');
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('canManage', false)->has('assignments.data', 1));

        $next = $this->membership();
        $this->assertSame([], $this->permissions());
        $this->get($this->url($next))->assertInertia(fn (Assert $page) => $page->has('assignments.data', 0)->has('options', 2));
        $this->assertDatabaseHas('user_branch_roles', ['membership_id' => $this->membership]);
    }

    public function test_only_roles_of_the_membership_clinic_are_assignable(): void
    {
        $this->actingAs($this->owner);
        $other = $this->makeRole('reception', 51);
        $platform = DB::table('roles')->insertGetId(['code' => 'support', 'name' => 'Support', 'scope' => 'platform', 'is_system' => false]);

        foreach ([$other, $platform, 999999] as $role) {
            $this->post($this->url, ['role_id' => $role])->assertSessionHasErrors('role_id');
        }
        $this->post($this->url, ['role_id' => $this->role, 'assigned_by' => $this->staff->id])->assertSessionHasErrors('assigned_by');
        $this->assertDatabaseCount('user_branch_roles', 0);

        // A shared built-in clinic role is assignable.
        $template = DB::table('roles')->insertGetId(['code' => 'template', 'name' => 'Template', 'scope' => 'clinic', 'is_system' => true]);
        $this->post($this->url, ['role_id' => $template])->assertSessionHasNoErrors();

        DB::table('clinic_branches')->where('id', $this->branch)->update(['status' => 'closed']);
        $this->post($this->url, ['role_id' => $this->role])->assertSessionHasErrors('role_id');
    }

    public function test_permissions_scope_and_listing(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $this->actingAs($this->owner)->post($this->url, ['role_id' => $this->role])->assertSessionHasNoErrors();
        $this->post($this->url, ['role_id' => $this->makeRole('nurse', 50)])->assertSessionHasNoErrors();

        $this->get($this->url.'?q=nur')->assertInertia(fn (Assert $page) => $page
            ->has('assignments.data', 1)->where('assignments.data.0.code', 'nurse'));
        $this->get($this->url.'?sort=code&dir=desc')->assertInertia(fn (Assert $page) => $page
            ->where('assignments.data.0.code', 'reception'));

        $otherBranch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'TWO', 'name' => 'Two']);
        $this->get(str_replace("branches/{$this->branch}/", "branches/{$otherBranch}/", $this->url))->assertNotFound();

        $viewer = User::factory()->create();
        $role = DB::table('roles')->insertGetId(['code' => 'branch_viewer', 'name' => 'Viewer', 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $viewer->id, 'role_id' => $role, 'assigned_at' => now()]);
        $this->actingAs($viewer)->get($this->url)->assertForbidden();
        foreach ([Permission::VIEW_BRANCH_MEMBERSHIPS, Permission::VIEW_BRANCH_ROLES] as $code) {
            $this->grant($role, $code);
        }
        // Permission lookups are cached per request, so look again as a fresh one.
        request()->attributes->replace([]);
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('canManage', false)->has('options', 0));
        $this->post($this->url, ['role_id' => $this->role])->assertForbidden();
        $this->delete("{$this->url}/{$this->role}")->assertForbidden();
    }

    public function test_database_guards_assignments_and_the_assigner_account(): void
    {
        $row = ['membership_id' => $this->membership, 'role_id' => $this->role, 'assigned_by' => $this->owner->id];
        DB::table('user_branch_roles')->insert($row);
        $spare = $this->makeRole('nurse', 50);

        $invalid = [
            'duplicate' => fn () => DB::table('user_branch_roles')->insert($row),
            'other clinic role' => fn () => DB::table('user_branch_roles')->insert([...$row, 'role_id' => $this->makeRole('cashier', 51)]),
            'no assigner' => fn () => DB::table('user_branch_roles')->insert([...$row, 'role_id' => $spare, 'assigned_by' => null]),
            'edited' => fn () => DB::table('user_branch_roles')->update(['role_id' => $spare]),
            'role moved' => fn () => DB::table('roles')->where('id', $this->role)->update(['clinic_id' => 51, 'code' => 'moved']),
            'role deleted' => fn () => DB::table('roles')->where('id', $this->role)->delete(),
        ];
        foreach ($invalid as $case => $write) {
            try {
                DB::transaction($write);
                $this->fail("Accepted: {$case}");
            } catch (QueryException) {
                $this->assertDatabaseCount('user_branch_roles', 1);
            }
        }

        $this->actingAs($this->owner)->delete('/settings/profile', ['password' => 'password'])->assertSessionHasErrors('password');
        $this->assertDatabaseHas('users', ['id' => $this->owner->id]);

        DB::table('user_branch_memberships')->where('id', $this->membership)->update(['status' => 'revoked']);
        $this->expectException(QueryException::class);
        DB::table('user_branch_roles')->delete();
    }

    private function membership(): int
    {
        return DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => 50, 'branch_id' => $this->branch, 'user_id' => $this->staff->id,
            'starts_at' => '2000-01-01 00:00:00', 'status' => 'active', 'is_primary' => false,
        ]);
    }

    private function makeRole(string $code, int $clinic): int
    {
        return DB::table('roles')->insertGetId(['code' => $code, 'name' => ucfirst($code), 'scope' => 'clinic', 'is_system' => false, 'clinic_id' => $clinic]);
    }

    private function grant(int $role, string $code): void
    {
        $permission = DB::table('permissions')->where('code', $code)->value('id')
            ?? DB::table('permissions')->insertGetId(['code' => $code, 'description' => $code, 'sensitivity' => 'low']);
        DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);
    }

    private function url(int $membership): string
    {
        return "/platform/tenants/clinics/50/branches/{$this->branch}/memberships/{$membership}/roles";
    }

    /** @return list<string> */
    private function permissions(): array
    {
        return app(BranchMembershipAccess::class)->permissions($this->staff, ClinicBranch::findOrFail($this->branch));
    }
}
