<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\InventoryCategory;
use App\Models\Finance\InventoryCategoryTranslation;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Finance\InventoryCategorySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class InventoryCategoryTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/inventory-categories';

    private User $actor;

    private int $otherClinicCategory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->grant(Permission::VIEW_INVENTORY_CATEGORIES, Permission::CREATE_INVENTORY_CATEGORIES, Permission::UPDATE_INVENTORY_CATEGORIES);
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $other = new InventoryCategory;
        $other->forceFill(['clinic_id' => 51, 'code' => 'OTHER', 'name' => 'Other clinic stock']);
        $other->save();
        $this->otherClinicCategory = $other->id;
        $this->actingAs($this->actor);
    }

    private function grant(string ...$codes): void
    {
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach ($codes as $code) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
    }

    private function revoke(string ...$codes): void
    {
        foreach ($codes as $code) {
            DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', $code)->value('id'))->delete();
        }
    }

    public function test_create_update_and_archive_restore_are_audited(): void
    {
        $this->post(self::URL, ['code' => 'consumables', 'name' => '  Consumables '])->assertSessionHasNoErrors();
        $category = InventoryCategory::query()->where('clinic_id', 50)->sole();
        $this->assertSame(['CONSUMABLES', 'Consumables', true], [$category->code, $category->name, $category->is_active]);
        $this->put(self::URL.'/'.$category->id, ['code' => 'SUPPLIES', 'name' => 'Dental supplies'])->assertSessionHasNoErrors();
        $this->patch(self::URL.'/'.$category->id.'/status', ['is_active' => false])->assertSessionHasNoErrors();
        $this->delete(self::URL.'/'.$category->id)->assertSessionHasNoErrors();
        $this->post(self::URL, ['code' => 'SUPPLIES', 'name' => 'Reused'])->assertSessionHasErrors('code');
        $this->post(self::URL.'/'.$category->id.'/restore')->assertSessionHasNoErrors();
        $category->refresh();
        $this->assertSame('SUPPLIES', $category->code);
        $this->assertFalse($category->is_active);
        $this->assertFalse($category->trashed());

        $logs = AuditLog::query()->where('entity_type', 'inventory_category')->get();
        $this->assertEqualsCanonicalizing([
            'clinic.inventory_category_created', 'clinic.inventory_category_updated', 'clinic.inventory_category_deactivated',
            'clinic.inventory_category_archived', 'clinic.inventory_category_create_refused', 'clinic.inventory_category_restored',
        ], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame(50, (int) $log->clinic_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_duplicate_code_and_invalid_input_are_rejected(): void
    {
        $this->post(self::URL, ['code' => 'RENT', 'name' => 'Rent'])->assertSessionHasNoErrors();
        $this->post(self::URL, ['code' => 'rent', 'name' => 'Again'])->assertSessionHasErrors('code');
        $this->post(self::URL, ['code' => str_repeat('A', 41), 'name' => 'x'])->assertSessionHasErrors('code');
        $this->post(self::URL, ['code' => 'GOOD', 'name' => str_repeat('x', 181)])->assertSessionHasErrors('name');
        $this->post(self::URL, ['code' => 'GOOD', 'name' => 'x', 'clinic_id' => 51, 'is_active' => false])->assertSessionHasErrors(['clinic_id', 'is_active']);
        $this->post(self::URL, ['code' => 'SUPPLIES', 'name' => 'Supplies'])->assertSessionHasNoErrors();
        $id = (int) InventoryCategory::query()->where('clinic_id', 50)->where('code', 'RENT')->value('id');
        $this->put(self::URL.'/'.$id, ['code' => 'SUPPLIES', 'name' => 'Other'])->assertSessionHasErrors('code');
        $this->assertDatabaseCount('inventory_categories', 3);
    }

    public function test_another_clinic_cannot_read_or_change_rows(): void
    {
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->component('clinic/inventory-categories/index')->where('categories.total', 0));
        $this->put(self::URL.'/'.$this->otherClinicCategory, ['code' => 'OTHER', 'name' => 'Changed'])->assertNotFound();
        $this->delete(self::URL.'/'.$this->otherClinicCategory)->assertNotFound();
        $this->get('/clinic/51/inventory-categories')->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('categories'));
        $this->post('/clinic/51/inventory-categories', ['code' => 'NEW', 'name' => 'x'])->assertForbidden();
        $this->put('/clinic/51/inventory-categories/'.$this->otherClinicCategory, ['code' => 'NEW', 'name' => 'x'])->assertForbidden();
        $this->assertDatabaseHas('inventory_categories', ['id' => $this->otherClinicCategory, 'clinic_id' => 51, 'code' => 'OTHER']);
        $this->assertDatabaseCount('inventory_categories', 1);
    }

    public function test_access_defaults_to_deny_without_inventory_permissions(): void
    {
        $category = InventoryCategory::factory()->create(['clinic_id' => 50, 'code' => 'DENY', 'name' => 'Denied']);
        $this->revoke(Permission::VIEW_INVENTORY_CATEGORIES, Permission::CREATE_INVENTORY_CATEGORIES, Permission::UPDATE_INVENTORY_CATEGORIES);
        $this->get(self::URL)->assertForbidden();
        $this->post(self::URL, ['code' => 'NEW', 'name' => 'New'])->assertForbidden();
        $this->put(self::URL.'/'.$category->id, ['code' => 'CHANGED', 'name' => 'Changed'])->assertForbidden();
        $this->assertDatabaseHas('inventory_categories', ['id' => $category->id, 'code' => 'DENY', 'name' => 'Denied']);
    }

    public function test_listing_search_filters_sort_and_paginates(): void
    {
        foreach (range(1, 26) as $number) {
            InventoryCategory::factory()->create(['clinic_id' => 50, 'code' => sprintf('CAT_%02d', $number), 'name' => sprintf('Category %02d', $number)]);
        }
        DB::table('inventory_categories')->where(['clinic_id' => 50, 'code' => 'CAT_26'])->update(['is_active' => false, 'name' => '100% gloves']);
        $this->get(self::URL.'?sort=code&page=2')->assertInertia(fn (Assert $page) => $page->where('categories.total', 26)->has('categories.data', 1));
        $this->get(self::URL.'?q=cat_07')->assertInertia(fn (Assert $page) => $page->where('categories.total', 1));
        $this->get(self::URL.'?q=%25')->assertInertia(fn (Assert $page) => $page->where('categories.total', 1));
        $this->get(self::URL.'?status=inactive')->assertInertia(fn (Assert $page) => $page->where('categories.data.0.code', 'CAT_26'));
        $this->get(self::URL.'?sort=unsafe')->assertInertia(fn (Assert $page) => $page->where('filters.sort', 'name'));
    }

    public function test_sqlite_schema_guards_identity_hard_delete_and_unique_codes(): void
    {
        $columns = array_column(DB::select('PRAGMA table_info(inventory_categories)'), 'name');
        $this->assertSame(['id', 'clinic_id', 'code', 'name', 'is_active', 'deleted_at'], $columns);
        $row = InventoryCategory::factory()->create(['clinic_id' => 50, 'code' => 'KEEP', 'name' => 'Keep']);
        foreach ([
            fn () => DB::table('inventory_categories')->insert(['clinic_id' => 50, 'code' => 'KEEP', 'name' => 'Duplicate']),
            fn () => DB::table('inventory_categories')->insert(['clinic_id' => 999, 'code' => 'GOOD', 'name' => 'Bad clinic']),
            fn () => DB::table('inventory_categories')->where('id', $row->id)->update(['clinic_id' => 51]),
            fn () => DB::table('inventory_categories')->where('id', $row->id)->delete(),
        ] as $write) {
            try {
                $write();
                $this->fail('The database accepted an invalid inventory category write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('inventory_categories', 2);
            }
        }
    }

    public function test_demo_seeder_is_idempotent_and_audits_each_insert(): void
    {
        $this->seed(InventoryCategorySeeder::class);
        $this->seed(InventoryCategorySeeder::class);
        $this->assertSame(11, DB::table('inventory_categories')->count());
        $this->assertSame(10, AuditLog::query()->where('action', 'clinic.inventory_category_created')->where('source', 'console')->count());
    }

    // Table 128 inventory_category_translations.
    private function languages(string ...$codes): void
    {
        foreach ($codes as $code) {
            DB::table('locales')->insertOrIgnore(['code' => $code, 'english_name' => $code, 'text_direction' => $code === 'en' ? 'LTR' : 'RTL', 'is_active' => true]);
            DB::table('clinic_supported_locales')->updateOrInsert(['clinic_id' => 50, 'locale_code' => $code], ['is_enabled' => true, 'is_default' => $code === 'en']);
        }
    }

    public function test_translations_are_added_changed_removed_restored_and_audited(): void
    {
        $this->languages('en', 'fa-AF');
        $this->post(self::URL, ['code' => 'GLOVES', 'name' => 'Gloves', 'translations' => ['fa-AF' => '  دستکش ', 'en' => '']])->assertSessionHasNoErrors();
        $category = InventoryCategory::query()->where('clinic_id', 50)->sole();
        $url = self::URL.'/'.$category->id;
        $names = fn () => DB::table('inventory_category_translations')->whereNull('deleted_at')->pluck('display_name', 'locale_code')->all();
        $this->assertSame(['fa-AF' => 'دستکش'], $names());

        // Only the translation changes: the category itself gets no update record.
        $this->put($url, ['code' => 'GLOVES', 'name' => 'Gloves', 'translations' => ['fa-AF' => 'دستکش طبی']])->assertSessionHasNoErrors();
        // Leaving the languages out touches nothing.
        $this->put($url, ['code' => 'GLOVES', 'name' => 'Gloves'])->assertSessionHasNoErrors();
        $this->assertSame(['fa-AF' => 'دستکش طبی'], $names());
        $this->put($url, ['code' => 'GLOVES', 'name' => 'Gloves', 'translations' => ['fa-AF' => '']])->assertSessionHasNoErrors();
        $this->assertSame([], $names());
        $this->put($url, ['code' => 'GLOVES', 'name' => 'Gloves', 'translations' => ['fa-AF' => 'دستکش']])->assertSessionHasNoErrors();
        $this->assertSame(['fa-AF' => 'دستکش'], $names());
        $this->assertDatabaseCount('inventory_category_translations', 1);
        $this->assertSame(0, AuditLog::query()->where('action', 'clinic.inventory_category_updated')->count());

        $logs = AuditLog::query()->where('entity_type', 'inventory_category_translation')->orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'removed', 'created'], $logs->map(fn (AuditLog $log): string => str_replace('clinic.inventory_category_translation_', '', $log->action))->all());
        foreach ($logs as $log) {
            $this->assertSame(50, (int) $log->clinic_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_a_missing_translation_falls_back_and_names_are_searched_and_sorted(): void
    {
        $this->languages('en', 'fa-AF', 'ps-AF');
        DB::table('clinics')->where('id', 50)->update(['default_locale_code' => 'fa-AF']);
        $this->post(self::URL, ['code' => 'GLOVES', 'name' => 'Gloves', 'translations' => ['fa-AF' => 'دستکش']])->assertSessionHasNoErrors();
        $this->post(self::URL, ['code' => 'MASKS', 'name' => 'Masks'])->assertSessionHasNoErrors();

        // The reader's language (en) has none: the default language is used, then the category's own name.
        $this->get(self::URL.'?sort=code')->assertInertia(fn (Assert $page) => $page
            ->where('categories.data.0.display_name', 'دستکش')
            ->where('categories.data.0.name', 'Gloves')
            ->where('categories.data.0.translations', ['fa-AF' => 'دستکش'])
            ->where('categories.data.1.display_name', 'Masks')
            ->has('locales', 3));
        $this->get(self::URL.'?q='.urlencode('دست'))->assertInertia(fn (Assert $page) => $page->where('categories.total', 1));
        $this->get(self::URL.'?sort=name&dir=desc')->assertInertia(fn (Assert $page) => $page->where('categories.data.0.code', 'GLOVES'));

        DB::table('inventory_category_translations')->update(['deleted_at' => now()]);
        $this->get(self::URL.'?sort=code')->assertInertia(fn (Assert $page) => $page->where('categories.data.0.display_name', 'Gloves'));
        $this->get(self::URL.'?q='.urlencode('دست'))->assertInertia(fn (Assert $page) => $page->where('categories.total', 0));
    }

    public function test_translations_are_refused_for_other_languages_clinics_and_users(): void
    {
        $this->languages('en', 'fa-AF');
        DB::table('clinic_supported_locales')->where(['clinic_id' => 50, 'locale_code' => 'ps-AF'])->delete();
        $input = ['code' => 'GLOVES', 'name' => 'Gloves'];
        foreach (['ps-AF', 'zz'] as $locale) {
            $this->post(self::URL, [...$input, 'translations' => [$locale => 'x']])->assertSessionHasErrors('translations');
        }
        $this->post(self::URL, [...$input, 'translations' => ['fa-AF' => str_repeat('a', 161)]])->assertSessionHasErrors('translations.fa-AF');
        $this->post(self::URL, [...$input, 'translations' => 'x'])->assertSessionHasErrors('translations');
        $this->assertDatabaseMissing('inventory_categories', ['clinic_id' => 50]);

        InventoryCategoryTranslation::factory()->create(['clinic_id' => 51, 'category_id' => $this->otherClinicCategory]);
        $this->put(self::URL.'/'.$this->otherClinicCategory, [...$input, 'translations' => ['fa-AF' => 'x']])->assertNotFound();
        $this->put('/clinic/51/inventory-categories/'.$this->otherClinicCategory, [...$input, 'translations' => ['en' => 'x']])->assertForbidden();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->has('categories.data', 0));
        $this->assertDatabaseCount('inventory_category_translations', 1);

        $mine = InventoryCategory::factory()->create(['clinic_id' => 50]);
        $this->revoke(Permission::UPDATE_INVENTORY_CATEGORIES);
        $this->put(self::URL.'/'.$mine->id, ['code' => $mine->code, 'name' => $mine->name, 'translations' => ['fa-AF' => 'x']])->assertForbidden();
        $this->assertDatabaseCount('inventory_category_translations', 1);
    }

    public function test_the_database_guards_translations_and_an_audit_failure_rolls_back(): void
    {
        $this->languages('en', 'fa-AF');
        $mine = InventoryCategory::factory()->create(['clinic_id' => 50]);
        $row = ['clinic_id' => 50, 'category_id' => $mine->id, 'locale_code' => 'fa-AF', 'display_name' => 'x'];
        DB::table('inventory_category_translations')->insert($row);
        foreach ([
            fn () => DB::table('inventory_category_translations')->insert($row),
            fn () => DB::table('inventory_category_translations')->insert([...$row, 'locale_code' => 'en', 'category_id' => $this->otherClinicCategory]),
            fn () => DB::table('inventory_category_translations')->insert([...$row, 'locale_code' => 'zz']),
            fn () => DB::table('inventory_category_translations')->insert([...$row, 'locale_code' => 'en', 'display_name' => ' ']),
            fn () => DB::table('inventory_category_translations')->update(['locale_code' => 'en']),
            fn () => DB::table('inventory_category_translations')->delete(),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('The database accepted an invalid translation.');
            } catch (QueryException) {
                $this->assertDatabaseCount('inventory_category_translations', 1);
            }
        }

        DB::unprepared("CREATE TRIGGER stop_translation_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'inventory_category_translation' BEGIN SELECT RAISE(ABORT, 'test'); END");
        $this->post(self::URL, ['code' => 'ROLLED', 'name' => 'Rolled', 'translations' => ['fa-AF' => 'x']])->assertServerError();
        $this->assertDatabaseMissing('inventory_categories', ['code' => 'ROLLED']);
    }

    public function test_the_seeder_adds_translations_once_for_enabled_languages(): void
    {
        $this->languages('en', 'fa-AF', 'ps-AF');
        $this->seed(InventoryCategorySeeder::class);
        $this->seed(InventoryCategorySeeder::class);
        $this->assertSame(15, DB::table('inventory_category_translations')->where('clinic_id', 50)->count());
    }
}
