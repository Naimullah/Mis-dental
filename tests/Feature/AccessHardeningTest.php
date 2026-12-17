<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Roles\Role;
use App\Models\Users\User;
use App\Services\Access\PlatformAccess;
use App\Services\Permissions\PermissionCatalog;
use App\Services\Users\PlatformAccounts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AccessHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        app(PermissionCatalog::class)->sync(true);
    }

    public function test_a_delegated_maintainer_cannot_change_the_owner_account(): void
    {
        $delegate = $this->maintainer();
        $url = '/platform/security/users/'.$this->owner->id;
        $input = ['username' => 'taken-over', 'name' => 'X', 'email' => 'attacker@example.test', 'scope' => 'platform'];

        $this->actingAs($delegate)->put($url, $input)->assertForbidden();
        $this->patch($url.'/status', ['is_active' => false])->assertForbidden();
        $this->assertSame($this->owner->email, $this->owner->fresh()->email);
        $this->assertTrue($this->owner->fresh()->is_active);

        $this->actingAs($this->owner)->delete('/settings/profile', ['password' => 'password'])->assertSessionHasErrors('password');
        $this->assertDatabaseHas('users', ['id' => $this->owner->id]);
    }

    public function test_a_grant_revoked_during_the_request_no_longer_authorizes_the_write(): void
    {
        $delegate = $this->maintainer();
        $target = User::factory()->create();
        $this->assertTrue(app(PlatformAccess::class)->allows($delegate, Permission::MANAGE_USERS));

        // Revoked after the permission was remembered, and just before the maintainer is locked.
        $revoked = false;
        DB::listen(function ($query) use (&$revoked, $delegate): void {
            if (! $revoked && str_contains($query->sql, 'from "users"')) {
                $revoked = true;
                DB::table('user_roles')->where('user_id', $delegate->id)->delete();
            }
        });

        try {
            app(PlatformAccounts::class)->setActive($delegate, $target, false);
            $this->fail('A revoked grant still authorized the change.');
        } catch (AuthorizationException|HttpException) {
            $this->assertTrue($target->fresh()->is_active);
        }
    }

    public function test_user_roles_accept_only_matching_platform_scopes(): void
    {
        $platformRole = DB::table('roles')->insertGetId(['code' => 'support', 'name' => 'Support', 'scope' => 'platform', 'is_system' => false]);
        $clinicRole = DB::table('roles')->insertGetId(['code' => 'helper', 'name' => 'Helper', 'scope' => 'clinic', 'is_system' => true]);
        $platform = User::factory()->create();
        $clinic = User::factory()->create(['scope' => 'clinic']);
        $row = fn (int $user, int $role) => ['user_id' => $user, 'role_id' => $role, 'assigned_at' => now()];

        DB::table('user_roles')->insert($row($platform->id, $platformRole));
        foreach ([
            fn () => DB::table('user_roles')->insert($row($clinic->id, $platformRole)),
            fn () => DB::table('user_roles')->insert($row($platform->id, $clinicRole)),
            fn () => DB::table('users')->where('id', $platform->id)->update(['scope' => 'clinic']),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('Mismatched scopes were accepted.');
            } catch (QueryException) {
                $this->assertDatabaseCount('user_roles', 1);
            }
        }
    }

    public function test_clinic_custom_roles_can_be_created_and_renamed(): void
    {
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        config(['roles.maintainer_ids' => [(string) $this->owner->id]]);
        $url = '/platform/security/roles';
        $role = ['code' => 'front_desk', 'name' => 'Front desk', 'scope' => 'clinic', 'clinic_id' => 50];

        $this->actingAs($this->owner)->post($url, $role)->assertSessionHasNoErrors();
        $this->post($url, $role)->assertSessionHasErrors('code');
        $this->post($url, [...$role, 'clinic_id' => 51])->assertSessionHasNoErrors();
        $this->get($url.'?scope=clinic&q=front_desk')->assertInertia(fn (Assert $page) => $page
            ->has('roles.data', 2)->has('roleClinics', 2));
        $this->post($url, [...$role, 'code' => 'x_role', 'clinic_id' => 999])->assertSessionHasErrors('clinic_id');
        $this->post($url, ['code' => 'y_role', 'name' => 'Y', 'scope' => 'platform', 'clinic_id' => 50])->assertSessionHasErrors('clinic_id');

        $id = Role::query()->where('clinic_id', 50)->where('code', 'front_desk')->value('id');
        $this->put("{$url}/{$id}", ['name' => 'Reception'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('roles', ['id' => $id, 'name' => 'Reception', 'scope' => 'clinic', 'clinic_id' => 50]);
        DB::table('clinics')->where('id', 50)->update(['status' => 'closed']);
        $this->put("{$url}/{$id}", ['name' => 'Closed'])->assertSessionHasErrors('name');

        $this->actingAs(User::factory()->create(['scope' => 'clinic']))->post($url, $role)->assertForbidden();
    }

    public function test_branch_permission_needs_membership_role_and_grant_together(): void
    {
        Route::middleware(['web', 'auth', 'branch.permission:clinic.schedule.view'])
            ->get('/test-clinic/{clinic}/branches/{branch}', fn () => 'ok');
        $this->ensureClinic(50);
        $staff = User::factory()->create(['scope' => 'clinic']);
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'ONE', 'name' => 'One']);
        $other = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'TWO', 'name' => 'Two']);
        $role = DB::table('roles')->insertGetId(['code' => 'desk', 'name' => 'Desk', 'scope' => 'clinic', 'is_system' => false, 'clinic_id' => 50]);
        $permission = DB::table('permissions')->insertGetId(['code' => 'clinic.schedule.view', 'description' => 'Test', 'sensitivity' => 'low']);
        $this->ensureClinic(51);
        $outside = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'ONE', 'name' => 'Outside']);
        $this->post(route('login.store'), ['email' => $staff->email, 'password' => 'password'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($staff);
        $this->get('/dashboard')->assertOk();
        $this->get('/platform/security/roles')->assertForbidden();
        $status = fn (int $id) => $this->get("/test-clinic/50/branches/{$id}")->getStatusCode();

        $this->assertSame(403, $status($branch));
        $membership = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => 50, 'branch_id' => $branch,
            'user_id' => $staff->id, 'starts_at' => '2000-01-01 00:00:00', 'status' => 'active', 'is_primary' => false]);
        $this->assertSame(403, $status($branch));
        DB::table('user_branch_roles')->insert(['membership_id' => $membership, 'role_id' => $role, 'assigned_by' => $this->owner->id]);
        $this->assertSame(403, $status($branch));
        DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);

        $this->assertSame(200, $status($branch));
        $this->get("/test-clinic/51/branches/{$branch}")->assertNotFound();
        $this->get("/test-clinic/51/branches/{$outside}")->assertForbidden();
        $second = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => 50, 'branch_id' => $other,
            'user_id' => $staff->id, 'starts_at' => '2000-01-01 00:00:00', 'status' => 'active', 'is_primary' => false]);
        $this->assertSame(403, $status($other));
        DB::table('user_branch_roles')->insert(['membership_id' => $second, 'role_id' => $role, 'assigned_by' => $this->owner->id]);
        $this->assertSame(200, $status($other));
        DB::table('user_branch_roles')->where('membership_id', $second)->delete();
        $this->assertSame(403, $status($other));
        DB::table('user_branch_memberships')->where('id', $membership)->update(['status' => 'suspended']);
        $this->assertSame(403, $status($branch));
        $this->actingAs($this->owner);
        $this->assertSame(403, $status($branch));
    }

    private function maintainer(): User
    {
        $user = User::factory()->create();
        $role = DB::table('roles')->insertGetId(['code' => 'account_keeper', 'name' => 'Keeper', 'scope' => 'platform', 'is_system' => false]);
        DB::table('role_permissions')->insert(['role_id' => $role,
            'permission_id' => DB::table('permissions')->where('code', Permission::MANAGE_USERS)->value('id')]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);

        return $user;
    }
}
