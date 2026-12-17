<?php

namespace Tests\Feature;

use App\Models\Roles\Role;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use App\Services\RolePermissions\RolePermissionEditor;
use App\Services\Roles\RoleCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Checklist editing of custom role permissions (direct, audited, never for system roles). */
class RolePermissionEditorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(RoleCatalog::class)->sync(apply: true);
        app(PermissionCatalog::class)->sync(true);
        config(['role-permissions.direct_edit' => true]);
    }

    private function actor(): User
    {
        $user = User::factory()->create(['scope' => 'platform', 'is_active' => true]);
        config(['roles.maintainer_ids' => [(string) $user->id]]);

        return $user;
    }

    private function customRole(string $scope = 'clinic', ?int $clinicId = null): Role
    {
        $role = new Role;
        $role->code = 'custom_'.$scope;
        $role->name = 'Custom '.$scope;
        $role->scope = $scope;
        $role->clinic_id = $scope === 'clinic' ? \App\Models\Clinics\Clinic::factory()->create()->id : $clinicId;
        $role->is_system = false;
        $role->save();

        return $role;
    }

    public function test_grants_and_revokes_the_difference_and_audits_each_change(): void
    {
        $actor = $this->actor();
        $role = $this->customRole();

        $this->actingAs($actor)->put("/platform/security/roles/{$role->id}/permissions", [
            'permissions' => ['clinic.patients.view', 'clinic.patients.create'],
        ])->assertRedirect();
        $this->assertSame(['clinic.patients.create', 'clinic.patients.view'], $role->permissions()->orderBy('code')->pluck('code')->all());

        $this->actingAs($actor)->put("/platform/security/roles/{$role->id}/permissions", [
            'permissions' => ['clinic.patients.view', 'clinic.settings.view'],
        ])->assertRedirect();
        $this->assertSame(['clinic.patients.view', 'clinic.settings.view'], $role->permissions()->orderBy('code')->pluck('code')->all());

        $this->assertSame(3, DB::table('audit_logs')->where('action', 'permission.granted')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'permission.revoked')->count());

        $this->actingAs($actor)->put("/platform/security/roles/{$role->id}/permissions", ['permissions' => []])->assertRedirect();
        $this->assertSame(0, $role->permissions()->count());
    }

    public function test_clinic_roles_cannot_hold_platform_permissions(): void
    {
        $role = $this->customRole();

        $this->actingAs($this->actor())->put("/platform/security/roles/{$role->id}/permissions", [
            'permissions' => ['platform.roles.manage'],
        ])->assertSessionHasErrors('permissions');
        $this->assertSame(0, $role->permissions()->count());
    }

    public function test_system_roles_are_editable_but_a_disabled_environment_is_refused(): void
    {
        $actor = $this->actor();
        $system = Role::query()->where('code', 'receptionist')->sole();
        $this->actingAs($actor)->put("/platform/security/roles/{$system->id}/permissions", [
            'permissions' => ['clinic.patients.view'],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['clinic.patients.view'], $system->permissions()->pluck('code')->all());

        $custom = $this->customRole();
        config(['role-permissions.direct_edit' => false]);
        $this->actingAs($actor)->put("/platform/security/roles/{$custom->id}/permissions", [
            'permissions' => ['clinic.patients.view'],
        ])->assertSessionHasErrors('permissions');
        $this->assertSame(0, $custom->permissions()->count());
        $this->assertFalse(RolePermissionEditor::enabled());
    }

    public function test_users_without_the_role_update_ability_are_forbidden(): void
    {
        $role = $this->customRole();

        $this->actingAs(User::factory()->create(['scope' => 'clinic']))
            ->put("/platform/security/roles/{$role->id}/permissions", ['permissions' => ['clinic.patients.view']])
            ->assertForbidden();
        $this->actingAs(User::factory()->create(['scope' => 'platform', 'is_active' => true]))
            ->put("/platform/security/roles/{$role->id}/permissions", ['permissions' => ['clinic.patients.view']])
            ->assertForbidden();
    }
}
