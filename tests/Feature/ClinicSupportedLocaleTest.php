<?php

namespace Tests\Feature;

use App\Models\Clinics\Clinic;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Clinics\BranchService;
use App\Services\Locales\LocaleService;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ClinicSupportedLocaleTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinics/50/supported-locales';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        DB::table('locales')->insertOrIgnore([
            ['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true],
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'ps-AF', 'english_name' => 'Pashto', 'text_direction' => 'RTL', 'is_active' => false],
        ]);
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
    }

    public function test_default_switch_is_atomic_scoped_and_audited(): void
    {
        $this->actingAs($this->owner);
        $this->assertDatabaseHas('clinic_supported_locales', ['clinic_id' => 50, 'locale_code' => 'en', 'is_default' => true]);
        $this->put(self::URL.'/fa-AF', ['action' => 'set_default'])->assertSessionHasErrors('action');
        $this->put(self::URL.'/ps-AF', ['action' => 'enable'])->assertSessionHasErrors('action');
        $this->put(self::URL.'/fa-AF', ['action' => 'enable'])->assertRedirect();
        $this->put(self::URL.'/fa-AF', ['action' => 'set_default'])->assertRedirect();
        $this->put(self::URL.'/fa-AF', ['action' => 'set_default'])->assertRedirect();
        $this->assertSame('fa-AF', Clinic::findOrFail(50)->default_locale_code);
        $this->assertSame('en', Clinic::findOrFail(51)->default_locale_code);
        $this->assertDatabaseHas('clinic_supported_locales', ['clinic_id' => 50, 'locale_code' => 'en', 'is_default' => false, 'is_enabled' => true]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'clinic.locale_default_changed')->count());
        $this->put(self::URL.'/fa-AF', ['action' => 'disable'])->assertSessionHasErrors('action');
        $this->put(self::URL.'/en', ['action' => 'disable'])->assertRedirect();
        $this->assertDatabaseHas('clinic_supported_locales', ['clinic_id' => 50, 'locale_code' => 'en', 'is_enabled' => false]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.locale_disabled', 'clinic_id' => 50]);
        $this->get(self::URL.'?state=default&q=Dari&sort=name&direction=desc')->assertInertia(fn (Assert $page) => $page
            ->component('platform/tenants/clinics/supported-locales/index')
            ->has('clinicLocales.data', 1)->where('clinicLocales.data.0.code', 'fa-AF'));
        $this->getJson(self::URL.'?sort=created_at')->assertUnprocessable();
    }

    public function test_branch_requires_enabled_membership_and_global_deactivation_protects_defaults(): void
    {
        $branches = app(BranchService::class);
        $this->actingAs($this->owner);
        $data = ['code' => 'BRANCH-1', 'name' => 'Branch one', 'default_locale_code' => 'fa-AF'];
        try {
            $branches->create($this->owner, 50, $data);
            $this->fail('Branch accepted a language outside the clinic membership.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('default_locale_code', $exception->errors());
        }

        $this->put(self::URL.'/fa-AF', ['action' => 'enable'])->assertRedirect();
        $branch = $branches->create($this->owner, 50, $data);
        $this->put(self::URL.'/fa-AF', ['action' => 'disable'])->assertSessionHasErrors('action');
        $locales = app(LocaleService::class);
        try {
            $locales->update('fa-AF', ['english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => false]);
            $this->fail('Global edit disabled a configured language.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('is_active', $exception->errors());
        }
        $this->assertSame('fa-AF', $branch->fresh()->default_locale_code);
        $this->expectException(ValidationException::class);
        $locales->deactivate('en');
    }

    public function test_memberships_enforce_keys_and_valid_defaults(): void
    {
        foreach ([
            ['clinic_id' => 50, 'locale_code' => 'en', 'is_enabled' => true, 'is_default' => false],
            ['clinic_id' => 50, 'locale_code' => 'fa-AF', 'is_enabled' => true, 'is_default' => true],
            ['clinic_id' => 50, 'locale_code' => 'fa-AF', 'is_enabled' => false, 'is_default' => true],
            ['clinic_id' => 50, 'locale_code' => 'zz', 'is_enabled' => true, 'is_default' => false],
            ['clinic_id' => 99999, 'locale_code' => 'fa-AF', 'is_enabled' => true, 'is_default' => false],
        ] as $row) {
            try {
                DB::transaction(fn () => DB::table('clinic_supported_locales')->insert($row));
                $this->fail('The database accepted an invalid membership.');
            } catch (QueryException) {
                $this->assertDatabaseCount('clinic_supported_locales', 2);
            }
        }
    }

    public function test_view_role_cannot_mutate_and_manage_role_can_view(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $reader = User::factory()->create();
        $this->actingAs($reader)->get(self::URL)->assertForbidden();
        $role = DB::table('roles')->insertGetId([
            'code' => 'clinic_locale_reader', 'name' => 'Clinic locale reader', 'scope' => 'platform', 'is_system' => false,
        ]);
        $grant = fn (string $code) => DB::table('role_permissions')->insert([
            'role_id' => $role,
            'permission_id' => DB::table('permissions')->where('code', $code)->value('id'),
        ]);
        $grant(Permission::VIEW_CLINIC_SUPPORTED_LOCALES);
        DB::table('user_roles')->insert(['user_id' => $reader->id, 'role_id' => $role, 'assigned_at' => now()]);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->put(self::URL.'/fa-AF', ['action' => 'enable'])->assertForbidden();
        DB::table('role_permissions')->where('role_id', $role)->delete();
        $grant(Permission::MANAGE_CLINIC_SUPPORTED_LOCALES);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('canManage', true));
        $this->put(self::URL.'/fa-AF', ['action' => 'enable', 'clinic_id' => 51])->assertSessionHasErrors('clinic_id');
        $this->put(self::URL.'/fa-AF', ['action' => 'enable'])->assertRedirect();
    }

    public function test_migration_backfills_clinic_and_branch_defaults(): void
    {
        $migration = require database_path('migrations/clinics/2026_11_29_150000_create_clinic_supported_locales_table.php');
        $branchMigration = require database_path('migrations/clinics/2026_11_29_160000_create_branch_supported_locales_table.php');
        $branchMigration->down();
        $migration->down();
        DB::table('clinic_branches')->insert([
            'clinic_id' => 50, 'code' => 'BRANCH-1', 'name' => 'Branch one', 'default_locale_code' => 'fa-AF',
        ]);
        $migration->up();
        $branchMigration->up();
        $this->assertDatabaseHas('clinic_supported_locales', ['clinic_id' => 50, 'locale_code' => 'en', 'is_enabled' => true, 'is_default' => true]);
        $this->assertDatabaseHas('clinic_supported_locales', ['clinic_id' => 50, 'locale_code' => 'fa-AF', 'is_enabled' => true, 'is_default' => false]);
        $this->assertDatabaseMissing('clinic_supported_locales', ['clinic_id' => 51, 'locale_code' => 'fa-AF']);
    }
}
