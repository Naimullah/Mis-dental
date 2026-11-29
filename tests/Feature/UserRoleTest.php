<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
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
        $this->get(self::URL.'?scope=clinic')->assertInertia(fn (Assert $page) => $page->where('assignments.total', 0));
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
