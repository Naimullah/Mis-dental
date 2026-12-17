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

class HrNameTranslationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $department;

    private int $position;

    private string $departments = '/platform/tenants/clinics/50/departments';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        DB::table('locales')->insertOrIgnore([
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'ps-AF', 'english_name' => 'Pashto', 'text_direction' => 'RTL', 'is_active' => true],
        ]);
        DB::table('clinic_supported_locales')->insertOrIgnore(['clinic_id' => 50, 'locale_code' => 'fa-AF', 'is_enabled' => true, 'is_default' => false]);
        $this->department = DB::table('departments')->insertGetId(['clinic_id' => 50, 'name' => 'Surgery']);
        $this->position = DB::table('positions')->insertGetId(['clinic_id' => 50, 'department_id' => $this->department, 'title' => 'Surgeon']);
    }

    public function test_translations_save_show_in_lists_remove_and_audit(): void
    {
        $this->actingAs($this->owner);
        $departmentUrl = "{$this->departments}/{$this->department}/translations";
        $positionUrl = "{$this->departments}/{$this->department}/positions/{$this->position}/translations";

        $this->put("{$departmentUrl}/fa-AF", ['display_name' => ' جراحی '])->assertSessionHasNoErrors();
        $this->put("{$positionUrl}/fa-AF", ['display_name' => 'جراح'])->assertSessionHasNoErrors();
        $this->put("{$positionUrl}/fa-AF", ['display_name' => 'جراح دندان'])->assertSessionHasNoErrors();
        $this->get($departmentUrl.'?q=جراحی&locale=fa-AF')->assertInertia(fn (Assert $page) => $page
            ->where('original', 'Surgery')->has('nameTranslationRows.data', 1));

        app()->setLocale('fa-AF');
        $this->withSession(['locale' => 'fa-AF'])->get($this->departments)->assertInertia(fn (Assert $page) => $page
            ->where('departments.data.0.localized_name', 'جراحی')->where('departments.data.0.name', 'Surgery'));
        $this->get("{$this->departments}/{$this->department}/positions")->assertInertia(fn (Assert $page) => $page
            ->where('positions.data.0.localized_title', 'جراح دندان'));

        $this->delete("{$departmentUrl}/fa-AF")->assertSessionHasNoErrors();
        $this->get($this->departments)->assertInertia(fn (Assert $page) => $page->where('departments.data.0.localized_name', null));
        foreach (['department_translation_created', 'department_translation_removed', 'position_translation_created', 'position_translation_updated'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.'.$event, 'clinic_id' => 50]);
        }
    }

    public function test_both_translation_pages_preserve_the_shared_interface_language_props(): void
    {
        $departmentUrl = "{$this->departments}/{$this->department}/translations";
        $positionUrl = "{$this->departments}/{$this->department}/positions/{$this->position}/translations";

        foreach ([
            [$departmentUrl, 'department', 'Department translations'],
            [$positionUrl, 'position', 'Position translations'],
        ] as [$url, $type, $heading]) {
            $this->actingAs($this->owner)->withSession(['locale' => 'fa-AF'])
                ->get($url)
                ->assertInertia(fn (Assert $page) => $page
                    ->component('platform/tenants/clinics/departments/translations')
                    ->where('type', $type)
                    ->where('locale', 'fa-AF')
                    ->where('direction', 'rtl')
                    ->where("translations.{$heading}", __($heading, [], 'fa-AF'))
                    ->where('locales.1.code', 'fa-AF')
                    ->where('locales.1.name', config('locales.supported.fa-AF.name'))
                    ->missing('locales.1.available')
                    ->has('nameTranslationRows.data', 0)
                    ->where('nameTranslationLocales.1.code', 'fa-AF')
                    ->where('nameTranslationLocales.1.available', true)
                    ->where('nameTranslationLocales.2.code', 'ps-AF')
                    ->where('nameTranslationLocales.2.available', false));
        }
    }

    public function test_language_scope_and_closed_clinic_rules(): void
    {
        $this->actingAs($this->owner);
        $url = "{$this->departments}/{$this->department}/translations";

        $this->put("{$url}/ps-AF", ['display_name' => 'جراحي'])->assertSessionHasErrors('locale_code');
        $this->put("{$url}/fa-AF", ['display_name' => '  '])->assertSessionHasErrors('display_name');
        $this->put("{$url}/fa-AF", ['display_name' => str_repeat('a', 161)])->assertSessionHasErrors('display_name');
        $this->get(str_replace('clinics/50', 'clinics/51', $url))->assertNotFound();
        $other = DB::table('departments')->insertGetId(['clinic_id' => 50, 'name' => 'Lab']);
        $this->get("{$this->departments}/{$other}/positions/{$this->position}/translations")->assertNotFound();

        DB::table('clinics')->where('id', 50)->update(['status' => 'closed']);
        $this->put("{$url}/fa-AF", ['display_name' => 'جراحی'])->assertSessionHasErrors('display_name');
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('canManage', false));
    }

    public function test_view_and_manage_permissions_are_separate_per_kind(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $viewer = User::factory()->create();
        $role = DB::table('roles')->insertGetId(['code' => 'dept_translator', 'name' => 'Viewer', 'scope' => 'platform', 'is_system' => false]);
        DB::table('role_permissions')->insert(['role_id' => $role,
            'permission_id' => DB::table('permissions')->where('code', Permission::VIEW_DEPARTMENT_TRANSLATIONS)->value('id')]);
        DB::table('user_roles')->insert(['user_id' => $viewer->id, 'role_id' => $role, 'assigned_at' => now()]);
        $url = "{$this->departments}/{$this->department}/translations";

        $this->actingAs($viewer)->get($url)->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->put("{$url}/fa-AF", ['display_name' => 'x'])->assertForbidden();
        $this->get("{$this->departments}/{$this->department}/positions/{$this->position}/translations")->assertForbidden();
    }

    public function test_database_guards_ownership_and_identity(): void
    {
        $row = ['clinic_id' => 50, 'department_id' => $this->department, 'locale_code' => 'fa-AF', 'display_name' => 'جراحی'];
        DB::table('department_translations')->insert($row);

        foreach ([
            fn () => DB::table('department_translations')->insert($row),
            fn () => DB::table('department_translations')->insert([...$row, 'clinic_id' => 51, 'locale_code' => 'ps-AF']),
            fn () => DB::table('department_translations')->update(['locale_code' => 'ps-AF']),
            fn () => DB::table('position_translations')->insert(['clinic_id' => 51, 'position_id' => $this->position, 'locale_code' => 'fa-AF', 'display_name' => 'x']),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('The database accepted an invalid translation.');
            } catch (QueryException) {
                $this->assertDatabaseCount('department_translations', 1);
                $this->assertDatabaseCount('position_translations', 0);
            }
        }
    }
}
