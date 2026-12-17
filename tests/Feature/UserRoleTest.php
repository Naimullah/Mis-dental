<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Roles\Role;
use App\Services\Permissions\PermissionCatalog;
use App\Models\Users\User;
use App\Services\Roles\RoleCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class UserRoleTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/security/user-roles';

    public function test_owner_can_grant_and_revoke_with_idempotent_audit_history(): void
    {
        $owner = $this->owner();
        $user = User::factory()->create();
        $role = $this->role('platform_admin');
        $pair = ['user_id' => $user->id, 'role_id' => $role->id];
        $this->actingAs($owner);

        $this->post(self::URL, $pair)->assertSessionHasNoErrors();
        $this->post(self::URL, $pair)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('user_roles', 1);
        $this->assertDatabaseCount('user_role_events', 1);
        $this->assertDatabaseHas('user_role_events', [...$pair, 'actor_id' => $owner->id, 'action' => 'granted']);
        $pivot = DB::table('user_roles')->where($pair)->first();
        $this->assertNotNull($pivot);
        $this->assertSame($owner->id, $pivot->assigned_by);
        $this->assertNotNull($pivot->assigned_at);
        $this->assertTrue($user->roles()->whereKey($role->id)->exists());
        $this->assertTrue($role->users()->whereKey($user->id)->exists());

        $this->withoutVite();
        $this->get(self::URL.'?scope=platform&role_id='.$role->id)->assertInertia(fn (Assert $page) => $page
            ->component('platform/security/user-roles/index')
            ->where('can.manageUserRoles', true)
            ->where('assignments.total', 1)
            ->where('assignments.data.0.assigned_by_name', $owner->name));
        $this->get(self::URL.'?scope=clinic')->assertInertia(fn (Assert $page) => $page->where('assignments.total', 1));
        $this->get(self::URL.'?role_id=99999')->assertInertia(fn (Assert $page) => $page->where('assignments.total', 0));

        $user->forceFill(['is_active' => false])->saveOrFail();
        $this->delete(self::URL, $pair)->assertStatus(303)->assertSessionHasNoErrors();
        $this->delete(self::URL, $pair)->assertStatus(303)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('user_roles', 0);
        $this->assertDatabaseCount('user_role_events', 2);
        $this->assertDatabaseHas('user_role_events', [...$pair, 'actor_id' => $owner->id, 'action' => 'revoked']);
    }

    public function test_assignment_authority_cannot_be_acquired_by_self_grant_or_role_maintenance(): void
    {
        $owner = $this->owner();
        $other = User::factory()->create();
        $role = $this->role('platform_admin');
        $pair = ['user_id' => $other->id, 'role_id' => $role->id];
        config(['roles.maintainer_ids' => [(string) $other->id]]);

        $this->get(self::URL)->assertRedirect(route('login'));
        $this->actingAs($other)->get(self::URL)->assertForbidden();
        $this->post(self::URL, $pair)->assertForbidden();
        $this->delete(self::URL, $pair)->assertForbidden();
        $this->actingAs($owner)->post(self::URL, [...$pair, 'user_id' => $owner->id])->assertForbidden();
        $owner->forceFill(['is_active' => false])->saveOrFail();
        $this->post(self::URL, $pair)->assertForbidden();
        $this->assertDatabaseCount('user_roles', 0);
        $this->assertDatabaseCount('user_role_events', 0);
    }

    public function test_clinic_accounts_and_roles_and_explicit_tenant_context_are_rejected(): void
    {
        $owner = $this->owner();
        $platform = User::factory()->create();
        $clinic = User::factory()->create(['scope' => 'clinic']);
        $inactive = User::factory()->create(['is_active' => false]);
        $role = $this->role('platform_admin');
        $clinicRole = $this->role('dentist');
        $this->ensureClinic(23);
        $customClinicRole = DB::table('roles')->insertGetId([
            'clinic_id' => 23, 'code' => 'clinic_team', 'name' => 'Clinic team', 'scope' => 'clinic', 'is_system' => false,
        ]);
        $pair = ['user_id' => $platform->id, 'role_id' => $role->id];
        $this->actingAs($owner);

        foreach ([$clinic->id, $inactive->id, 99999] as $userId) {
            $this->postJson(self::URL, [...$pair, 'user_id' => $userId])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        }
        foreach ([$clinicRole->id, $customClinicRole, 99999] as $roleId) {
            $this->postJson(self::URL, [...$pair, 'role_id' => $roleId])->assertUnprocessable()->assertJsonValidationErrors('role_id');
            $this->deleteJson(self::URL, [...$pair, 'role_id' => $roleId])->assertUnprocessable()->assertJsonValidationErrors('role_id');
        }
        foreach (['clinic_id', 'branch_id', 'scope', 'assigned_by', 'assigned_at'] as $field) {
            $this->postJson(self::URL, [...$pair, $field => null])->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->deleteJson(self::URL, [...$pair, 'user_id' => $clinic->id])->assertUnprocessable()->assertJsonValidationErrors('user_id');

        config(['role-permissions.owner_user_id' => $clinic->id]);
        $this->actingAs($clinic)->postJson(self::URL, $pair)->assertForbidden();
        $this->assertDatabaseCount('user_roles', 0);
        $this->assertDatabaseCount('user_role_events', 0);
    }

    public function test_admin_needs_explicit_grant_and_can_only_manage_other_non_owner_accounts(): void
    {
        $this->withoutVite();
        $owner = $this->owner();
        $admin = User::factory()->unverified()->create();
        $target = User::factory()->unverified()->create();
        $role = $this->role('platform_admin');
        $admin->roles()->attach($role->id, ['assigned_at' => now(), 'assigned_by' => $owner->id]);
        $this->actingAs($admin)->get(self::URL)->assertForbidden();

        app(PermissionCatalog::class)->sync(true);
        $permission = Permission::where('code', Permission::MANAGE_USER_ROLES)->sole();
        $role->permissions()->attach($permission->id);
        $this->get(self::URL)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('assignments.data.0.can_revoke', false)
            ->has('userOptions', 1)->where('userOptions.0.id', $target->id));
        $this->assertFalse($admin->can('platform.role-permissions.manage'));
        foreach ([$admin, $owner] as $protected) {
            $input = ['user_id' => $protected->id, 'role_id' => $role->id];
            $this->post(self::URL, $input)->assertForbidden();
            $this->delete(self::URL, $input)->assertForbidden();
        }
        $pair = ['user_id' => $target->id, 'role_id' => $role->id];
        $this->post(self::URL, $pair)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('user_roles', [...$pair, 'assigned_by' => $admin->id]);
        $this->delete(self::URL, $pair)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('user_roles', $pair);
        $this->assertDatabaseHas('user_role_events', [...$pair, 'actor_id' => $admin->id, 'action' => 'revoked']);
        $role->permissions()->detach($permission->id);
        $this->post(self::URL, $pair)->assertForbidden();
    }

    public function test_local_super_admin_is_scoped_repeatable_and_cannot_delegate_the_role(): void
    {
        $this->withoutVite();
        $owner = $this->owner();
        $other = User::factory()->create();
        config([
            'accounts.maintainer_ids' => [(string) $owner->id],
            'admin-seeders.local_admin_password' => 'local-test-password',
            'roles.local_super_admin_id' => 3,
            'roles.definitions' => [...config('roles.definitions'),
                ['code' => 'local_super_admin', 'name' => 'Local Super Administrator', 'scope' => 'platform']],
        ]);
        app(PermissionCatalog::class)->sync(true);
        $this->seed(\Database\Seeders\LocalAdminSeeder::class);
        $this->seed(\Database\Seeders\LocalAdminSeeder::class);
        $admin = User::where('email', 'admin@admin.com')->sole();
        $role = $this->role('local_super_admin');
        $codes = Permission::where('code', 'like', 'platform.%')->pluck('code')->all();
        $this->assertEqualsCanonicalizing($codes, $role->permissions()->pluck('permissions.code')->all());
        $this->assertTrue($admin->can($codes));
        $this->assertFalse($admin->can('platform.role-permissions.manage'));
        $this->actingAs($admin)->get(self::URL)->assertOk();
        $this->post(self::URL, ['user_id' => $other->id, 'role_id' => $role->id])->assertForbidden();
        $this->assertFalse($other->can(Permission::MANAGE_USER_ROLES));
        config(['roles.local_super_admin_id' => 0]);
        app(\App\Services\Access\PlatformAccess::class)->forget($admin);
        $this->assertFalse($admin->can(Permission::MANAGE_USER_ROLES));
        $this->assertFalse($admin->can(Permission::VIEW_AUDIT_LOGS));
    }

    private function owner(): User
    {
        app(RoleCatalog::class)->sync(apply: true);
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);

        return $owner;
    }

    private function role(string $code): Role
    {
        return Role::query()->where('code', $code)->firstOrFail();
    }
}
