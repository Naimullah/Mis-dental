<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BranchSupportedLocaleTest extends TestCase
{
    use RefreshDatabase;

    private int $branch;

    private string $url;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        DB::table('locales')->insertOrIgnore([
            ['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true],
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
        ]);
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        DB::table('clinic_supported_locales')->insert(['clinic_id' => 50, 'locale_code' => 'fa-AF', 'is_enabled' => true, 'is_default' => false]);
        $this->branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'MAIN', 'name' => 'Main']);
        $this->url = "/platform/tenants/clinics/50/branches/{$this->branch}/supported-locales";
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
    }

    public function test_inheritance_default_changes_and_parent_conflicts(): void
    {
        $this->actingAs($this->owner);
        $this->get($this->url.'?state=default')->assertInertia(fn (Assert $page) => $page
            ->has('clinicLocales.data', 1)
            ->where('clinicLocales.data.0.code', 'en')
            ->where('clinicLocales.data.0.override_enabled', null));
        $this->put($this->url.'/en', ['action' => 'disable'])->assertSessionHasErrors('action');
        $this->put($this->url.'/fa-AF', ['action' => 'disable'])->assertRedirect();
        $this->put($this->url.'/fa-AF', ['action' => 'set_default'])->assertSessionHasErrors('default_locale_code');
        $this->put('/platform/tenants/clinics/50/supported-locales/fa-AF', ['action' => 'set_default'])
            ->assertSessionHasErrors('default_locale_code');
        $this->put($this->url.'/fa-AF', ['action' => 'inherit'])->assertRedirect();
        $this->put($this->url.'/fa-AF', ['action' => 'set_default'])->assertRedirect();
        $this->assertDatabaseHas('clinic_branches', ['id' => $this->branch, 'default_locale_code' => 'fa-AF']);
        $this->assertDatabaseHas('branch_supported_locales', ['branch_id' => $this->branch, 'locale_code' => 'fa-AF', 'is_default' => true]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'branch.locale_default_changed', 'clinic_id' => 50]);

        $this->put($this->url.'/en', ['action' => 'disable'])->assertRedirect();
        $this->put($this->url.'/fa-AF', ['action' => 'inherit_default'])->assertSessionHasErrors('default_locale_code');
        $this->put($this->url.'/en', ['action' => 'inherit'])->assertRedirect();
        $this->put($this->url.'/fa-AF', ['action' => 'inherit_default'])->assertRedirect();
        $this->assertDatabaseHas('clinic_branches', ['id' => $this->branch, 'default_locale_code' => null]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'branch.locale_default_inherited', 'clinic_id' => 50]);
    }

    public function test_platform_roles_and_branch_ownership_are_enforced(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $user = User::factory()->create();
        $this->actingAs($user)->get($this->url)->assertForbidden();
        $role = DB::table('roles')->insertGetId([
            'code' => 'branch_locale_reader', 'name' => 'Branch locale reader', 'scope' => 'platform', 'is_system' => false,
        ]);
        DB::table('role_permissions')->insert([
            'role_id' => $role,
            'permission_id' => DB::table('permissions')->where('code', Permission::VIEW_BRANCH_SUPPORTED_LOCALES)->value('id'),
        ]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->put($this->url.'/fa-AF', ['action' => 'disable'])->assertForbidden();
        $this->actingAs($this->owner)->get(str_replace('clinics/50', 'clinics/51', $this->url))->assertNotFound();
    }

    public function test_database_rejects_cross_clinic_nonmember_duplicate_and_disabled_default_rows(): void
    {
        DB::table('clinic_branches')->where('id', $this->branch)->update(['default_locale_code' => 'en']);
        $row = ['clinic_id' => 50, 'branch_id' => $this->branch, 'locale_code' => 'en', 'is_enabled' => true, 'is_default' => false];
        foreach ([
            $row, [...$row, 'clinic_id' => 51],
            [...$row, 'locale_code' => 'zz'],
            [...$row, 'locale_code' => 'fa-AF', 'is_default' => true],
            [...$row, 'locale_code' => 'fa-AF', 'is_enabled' => false, 'is_default' => true],
        ] as $invalid) {
            try {
                DB::transaction(fn () => DB::table('branch_supported_locales')->insert($invalid));
                $this->fail('Invalid branch locale accepted.');
            } catch (QueryException) {
                $this->assertDatabaseCount('branch_supported_locales', 1);
            }
        }
    }
}
