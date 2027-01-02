<?php

namespace Tests\Feature;

use App\Models\Branches\ClinicBranch;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Models\Users\UserBranchMembership;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BypassesBranchLifecycle;
use Tests\TestCase;

class BranchMembershipTest extends TestCase
{
    use BypassesBranchLifecycle;
    use RefreshDatabase;

    private User $owner;

    private User $staff;

    private int $branch;

    private int $second;

    private int $foreign;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2040-01-10 08:00:00', 'UTC'));
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->staff = User::factory()->create(['scope' => 'clinic', 'name' => 'Zahra Nurse']);
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->branch = $this->makeBranch(50, 'ONE');
        $this->second = $this->makeBranch(50, 'TWO');
        $this->foreign = $this->makeBranch(51, 'ONE');
        $this->url = $this->url($this->branch);
    }

    public function test_grant_stores_utc_audits_and_gives_access_only_in_period(): void
    {
        $this->actingAs($this->owner)->post($this->url, $this->payload([
            'starts_at' => '2040-01-10T12:00', 'ends_at' => '2040-01-20T12:00',
        ]))->assertSessionHasNoErrors();

        $this->assertDatabaseHas('user_branch_memberships', [
            'clinic_id' => 50, 'branch_id' => $this->branch, 'status' => 'active',
            'starts_at' => '2040-01-10 07:30:00', 'ends_at' => '2040-01-20 07:30:00',
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'branch.membership_granted', 'clinic_id' => 50]);
        $this->assertTrue($this->allowed($this->branch));
        $this->assertFalse($this->allowed($this->second));

        $this->travelTo(Carbon::parse('2040-01-10 07:29:00', 'UTC'));
        $this->assertFalse($this->allowed($this->branch));
        $this->travelTo(Carbon::parse('2040-01-20 07:30:00', 'UTC'));
        $this->assertFalse($this->allowed($this->branch));
    }

    public function test_suspension_revocation_and_inactive_parents_deny_access(): void
    {
        $this->withoutBranchLifecycleGuard();
        $this->actingAs($this->owner)->post($this->url, $this->payload())->assertSessionHasNoErrors();
        $id = UserBranchMembership::query()->sole()->id;
        $status = fn (string $next) => $this->patch("{$this->url}/{$id}/status", ['status' => $next]);

        $status('suspended')->assertSessionHasNoErrors();
        $this->assertFalse($this->allowed($this->branch));
        $status('active')->assertSessionHasNoErrors();
        $this->assertTrue($this->allowed($this->branch));

        foreach (['clinic_branches' => $this->branch, 'clinics' => 50] as $table => $key) {
            DB::table($table)->where('id', $key)->update(['status' => 'suspended']);
            $this->assertFalse($this->allowed($this->branch), $table);
            DB::table($table)->where('id', $key)->update(['status' => 'draft']);
        }
        $this->staff->forceFill(['is_active' => false])->save();
        $this->assertFalse($this->allowed($this->branch));
        $this->staff->forceFill(['is_active' => true])->save();

        $status('revoked')->assertSessionHasNoErrors();
        $this->assertFalse($this->allowed($this->branch));
        $status('active')->assertSessionHasErrors('status');
        $this->put("{$this->url}/{$id}", ['ends_at' => null, 'is_primary' => false])->assertSessionHasErrors('status');
        foreach (['suspended', 'reactivated', 'revoked'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'branch.membership_'.$event]);
        }

        // Access can be granted again as a new row.
        $this->post($this->url, $this->payload())->assertSessionHasNoErrors();
        $this->assertDatabaseCount('user_branch_memberships', 2);
        $this->assertTrue($this->allowed($this->branch));
    }

    public function test_overlap_primary_member_scope_and_input_rules(): void
    {
        $this->actingAs($this->owner)->post($this->url, $this->payload(['is_primary' => true]))->assertSessionHasNoErrors();

        $this->post($this->url, $this->payload())->assertSessionHasErrors('starts_at');
        $this->post($this->url($this->second), $this->payload(['is_primary' => true]))->assertSessionHasErrors('is_primary');
        $this->post($this->url($this->second), $this->payload())->assertSessionHasNoErrors();
        $this->post($this->url, $this->payload(['user_id' => $this->owner->id]))->assertSessionHasErrors('user_id');
        $this->post($this->url, $this->payload(['ends_at' => '2040-01-01T00:00']))->assertSessionHasErrors('ends_at');
        $this->post($this->url, $this->payload(['status' => 'active']))->assertSessionHasErrors('status');
        $this->post($this->url, $this->payload(['clinic_id' => 51]))->assertSessionHasErrors('clinic_id');

        $id = UserBranchMembership::query()->where('branch_id', $this->branch)->sole()->id;
        $this->put("{$this->url}/{$id}", ['ends_at' => null, 'is_primary' => true, 'user_id' => $this->owner->id])
            ->assertSessionHasErrors('user_id');
        $this->put("{$this->url}/{$id}", ['ends_at' => '2040-03-01T00:00', 'is_primary' => false])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('audit_logs', ['action' => 'branch.membership_updated']);
        // Once the first period has an end, a later period for the same branch is fine.
        $this->post($this->url, $this->payload(['starts_at' => '2040-03-01T00:00']))->assertSessionHasNoErrors();

        DB::table('clinic_branches')->where('id', $this->branch)->update(['status' => 'closed']);
        $this->post($this->url, $this->payload(['starts_at' => '2041-01-01T00:00']))->assertSessionHasErrors('status');
        $this->patch("{$this->url}/{$id}/status", ['status' => 'revoked'])->assertSessionHasNoErrors();
    }

    public function test_branch_scoping_and_permissions(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $this->actingAs($this->owner)->post($this->url, $this->payload())->assertSessionHasNoErrors();
        $id = UserBranchMembership::query()->sole()->id;

        $this->get("/platform/tenants/clinics/50/branches/{$this->foreign}/memberships")->assertNotFound();
        $this->patch($this->url($this->second)."/{$id}/status", ['status' => 'revoked'])->assertNotFound();

        $viewer = User::factory()->create();
        $this->actingAs($viewer)->get($this->url)->assertForbidden();
        $role = DB::table('roles')->insertGetId(['code' => 'membership_viewer', 'name' => 'Viewer', 'scope' => 'platform', 'is_system' => false]);
        DB::table('role_permissions')->insert(['role_id' => $role,
            'permission_id' => DB::table('permissions')->where('code', Permission::VIEW_BRANCH_MEMBERSHIPS)->value('id')]);
        DB::table('user_roles')->insert(['user_id' => $viewer->id, 'role_id' => $role, 'assigned_at' => now()]);

        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('canManage', false)->has('users', 0));
        $this->post($this->url, $this->payload())->assertForbidden();
        $this->patch("{$this->url}/{$id}/status", ['status' => 'revoked'])->assertForbidden();
        $this->actingAs($this->staff)->get($this->url)->assertForbidden();
    }

    public function test_listing_searches_sorts_filters_and_paginates(): void
    {
        $this->actingAs($this->owner)->post($this->url, $this->payload())->assertSessionHasNoErrors();
        foreach (range(1, 10) as $number) {
            $user = User::factory()->create(['scope' => 'clinic', 'name' => 'Other '.$number]);
            $this->post($this->url, $this->payload(['user_id' => $user->id, 'starts_at' => '2040-02-01T09:00']))->assertSessionHasNoErrors();
        }

        $this->get($this->url.'?per_page=10')->assertInertia(fn (Assert $page) => $page
            ->has('memberships.data', 10)->where('memberships.total', 11));
        $this->get($this->url.'?q=zahra')->assertInertia(fn (Assert $page) => $page
            ->has('memberships.data', 1)->where('memberships.data.0.starts_at', '2040-01-01T09:00'));
        $this->get($this->url.'?period=upcoming&status=active&primary=no')->assertInertia(fn (Assert $page) => $page
            ->where('memberships.total', 10));
        $this->get($this->url.'?period=current&sort=nonsense')->assertInertia(fn (Assert $page) => $page
            ->where('memberships.total', 1)->where('filters.sort', 'starts_at'));
        $this->get($this->url.'?sort=user_name&dir=desc')->assertInertia(fn (Assert $page) => $page
            ->where('memberships.data.0.user_name', 'Zahra Nurse'));
    }

    public function test_database_enforces_ownership_history_and_overlap(): void
    {
        $row = ['clinic_id' => 50, 'branch_id' => $this->branch, 'user_id' => $this->staff->id,
            'starts_at' => '2040-01-01 00:00:00', 'status' => 'active', 'is_primary' => true];
        $id = DB::table('user_branch_memberships')->insertGetId($row);
        $next = [...$row, 'branch_id' => $this->second, 'is_primary' => false];

        $invalid = [
            'branch of another clinic' => fn () => DB::table('user_branch_memberships')->insert([...$next, 'branch_id' => $this->foreign]),
            'platform user' => fn () => DB::table('user_branch_memberships')->insert([...$next, 'user_id' => $this->owner->id]),
            'unknown status' => fn () => DB::table('user_branch_memberships')->insert([...$next, 'status' => 'open']),
            'end before start' => fn () => DB::table('user_branch_memberships')->insert([...$next, 'ends_at' => '2039-01-01 00:00:00']),
            'second primary' => fn () => DB::table('user_branch_memberships')->insert([...$next, 'is_primary' => true]),
            'overlap' => fn () => DB::table('user_branch_memberships')->insert([...$row, 'is_primary' => false]),
            'moved' => fn () => DB::table('user_branch_memberships')->where('id', $id)->update(['branch_id' => $this->second]),
            'restarted' => fn () => DB::table('user_branch_memberships')->where('id', $id)->update(['starts_at' => '2041-01-01 00:00:00']),
            'deleted' => fn () => DB::table('user_branch_memberships')->where('id', $id)->delete(),
            'user deleted' => fn () => DB::table('users')->where('id', $this->staff->id)->delete(),
        ];
        foreach ($invalid as $case => $write) {
            try {
                DB::transaction($write);
                $this->fail("Accepted: {$case}");
            } catch (QueryException) {
                $this->assertDatabaseCount('user_branch_memberships', 1);
            }
        }

        DB::table('user_branch_memberships')->where('id', $id)->update(['status' => 'revoked']);
        $this->expectException(QueryException::class);
        DB::table('user_branch_memberships')->where('id', $id)->update(['status' => 'active']);
    }

    public function test_account_closure_retains_branch_memberships(): void
    {
        $this->actingAs($this->owner)->post($this->url, $this->payload())->assertSessionHasNoErrors();

        $this->actingAs($this->staff)->delete('/settings/profile', ['password' => 'password'])
            ->assertRedirect(route('home'));
        $this->assertFalse($this->staff->fresh()->is_active);
        $this->assertDatabaseHas('user_branch_memberships', ['user_id' => $this->staff->id, 'branch_id' => $this->branch]);
    }

    private function makeBranch(int $clinic, string $code): int
    {
        return DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => $code, 'name' => $code, 'time_zone' => 'Asia/Kabul']);
    }

    private function url(int $branch): string
    {
        return "/platform/tenants/clinics/50/branches/{$branch}/memberships";
    }

    /** @param array<string, mixed> $override */
    private function payload(array $override = []): array
    {
        return [...['user_id' => $this->staff->id, 'starts_at' => '2040-01-01T09:00', 'ends_at' => null, 'is_primary' => false], ...$override];
    }

    private function allowed(int $branch): bool
    {
        return app(BranchMembershipAccess::class)->allows($this->staff, ClinicBranch::findOrFail($branch));
    }
}
