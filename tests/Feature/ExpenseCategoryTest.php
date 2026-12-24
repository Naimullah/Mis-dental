<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\ExpenseCategory;
use App\Models\Finance\ExpenseCategoryTranslation;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Finance\ExpenseCategorySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 115 expense_categories: clinic scope, sheet cases, audit, database guards and seed data. */
class ExpenseCategoryTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/expense-categories';

    private User $actor;

    private int $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->grant(Permission::VIEW_EXPENSE_CATEGORIES, Permission::CREATE_EXPENSE_CATEGORIES, Permission::UPDATE_EXPENSE_CATEGORIES);
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $this->other = ExpenseCategory::factory()->create(['clinic_id' => 51, 'code' => 'RENT', 'name' => 'Other clinic rent'])->id;
        $this->actingAs($this->actor);
    }

    private function grant(string ...$codes): void
    {
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach ($codes as $code) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
    }

    private function revoke(string $code): void
    {
        DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', $code)->value('id'))->delete();
    }

    public function test_a_valid_create_and_update_succeed_and_are_audited(): void
    {
        $this->post(self::URL, ['code' => ' rent ', 'name' => '  Rent '])->assertSessionHasNoErrors();
        $category = ExpenseCategory::query()->where('clinic_id', 50)->sole();
        $this->assertSame(['RENT', 'Rent', true], [$category->code, $category->name, $category->is_active]);
        $url = self::URL.'/'.$category->id;
        $this->put($url, ['code' => 'RENT', 'name' => 'Building rent'])->assertSessionHasNoErrors();
        $this->put($url, ['name' => 'Building rent'])->assertSessionHasNoErrors();
        $this->patch($url.'/status', ['is_active' => false])->assertSessionHasNoErrors();
        $this->patch($url.'/status', ['is_active' => true])->assertSessionHasNoErrors();

        $logs = AuditLog::where('entity_type', 'expense_category')->get();
        $this->assertEqualsCanonicalizing(['clinic.expense_category_created', 'clinic.expense_category_updated',
            'clinic.expense_category_deactivated', 'clinic.expense_category_activated'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame($this->actor->id, (int) $log->actor_id);
            $this->assertSame(50, $log->clinic_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_a_duplicate_code_is_rejected_in_one_clinic_only_and_bad_input_refused(): void
    {
        $this->post(self::URL, ['code' => 'RENT', 'name' => 'Rent'])->assertSessionHasNoErrors();
        $this->post(self::URL, ['code' => 'rent', 'name' => 'Again'])->assertSessionHasErrors('code');
        $this->assertSame(1, AuditLog::where('action', 'clinic.expense_category_write_refused')->where('result', 'failure')->count());
        $this->post(self::URL, ['code' => 'A', 'name' => 'x'])->assertSessionHasErrors('code');
        $this->post(self::URL, ['code' => 'GOOD', 'name' => "bad\u{202E}"])->assertSessionHasErrors('name');
        $this->post(self::URL, ['code' => 'GOOD', 'name' => str_repeat('x', 181)])->assertSessionHasErrors('name');
        $this->post(self::URL, ['code' => 'GOOD', 'name' => 'x', 'clinic_id' => 51, 'is_active' => false])->assertSessionHasErrors(['clinic_id', 'is_active']);
        $id = ExpenseCategory::query()->where('clinic_id', 50)->sole()->id;
        $this->put(self::URL.'/'.$id, ['code' => 'MOVED', 'name' => 'x'])->assertSessionHasErrors('code');
        $this->assertDatabaseCount('expense_categories', 2);
    }

    public function test_another_clinic_cannot_be_read_or_changed(): void
    {
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->component('clinic/expense-categories/index')->has('categories.data', 0));
        $this->put(self::URL.'/'.$this->other, ['name' => 'Taken'])->assertNotFound();
        $this->patch(self::URL.'/'.$this->other.'/status', ['is_active' => false])->assertNotFound();
        $this->get('/clinic/51/expense-categories')->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('categories'));
        $this->post('/clinic/51/expense-categories', ['code' => 'NEW', 'name' => 'x'])->assertForbidden();
        $this->put('/clinic/51/expense-categories/'.$this->other, ['name' => 'Taken'])->assertForbidden();
        $this->assertDatabaseHas('expense_categories', ['id' => $this->other, 'name' => 'Other clinic rent', 'is_active' => true]);
        $this->assertDatabaseCount('expense_categories', 1);
    }

    public function test_permissions_default_deny_and_view_cannot_change(): void
    {
        $category = ExpenseCategory::factory()->create(['clinic_id' => 50]);
        $this->revoke(Permission::CREATE_EXPENSE_CATEGORIES);
        $this->revoke(Permission::UPDATE_EXPENSE_CATEGORIES);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('abilities', ['view' => true, 'create' => false, 'update' => false])->where('clinicContext.expenseCategories', true));
        $this->post(self::URL, ['code' => 'NEW', 'name' => 'x'])->assertForbidden();
        $this->put(self::URL.'/'.$category->id, ['name' => 'x'])->assertForbidden();
        $this->patch(self::URL.'/'.$category->id.'/status', ['is_active' => false])->assertForbidden();
        $this->revoke(Permission::VIEW_EXPENSE_CATEGORIES);
        $this->get(self::URL)->assertForbidden();
        $this->actingAs(User::factory()->create(['scope' => 'platform']))->get(self::URL)->assertForbidden();
        $this->actingAs(User::factory()->create(['scope' => 'clinic']))->get(self::URL)->assertForbidden();
        auth()->logout();
        $this->get(self::URL)->assertRedirect(route('login'));
    }

    public function test_an_inactive_clinic_is_refused(): void
    {
        DB::table('clinics')->where('id', 50)->update(['status' => 'closed']);
        $this->get(self::URL)->assertForbidden();
        $this->post(self::URL, ['code' => 'NEW', 'name' => 'x'])->assertForbidden();
        $this->assertDatabaseCount('expense_categories', 1);
    }

    public function test_listing_searches_filters_sorts_and_paginates(): void
    {
        foreach (range(1, 26) as $number) {
            ExpenseCategory::factory()->create(['clinic_id' => 50, 'code' => sprintf('CODE_%02d', $number), 'name' => sprintf('Name %02d', $number)]);
        }
        DB::table('expense_categories')->where(['clinic_id' => 50, 'code' => 'CODE_26'])->update(['is_active' => false, 'name' => '100% care']);

        $this->get(self::URL.'?sort=code&page=2')->assertInertia(fn (Assert $page) => $page->where('categories.total', 26)->has('categories.data', 1));
        $this->get(self::URL.'?q=code_07')->assertInertia(fn (Assert $page) => $page->where('categories.total', 1));
        $this->get(self::URL.'?q=%25')->assertInertia(fn (Assert $page) => $page->where('categories.total', 1));
        $this->get(self::URL.'?status=inactive')->assertInertia(fn (Assert $page) => $page->where('categories.data.0.code', 'CODE_26'));
        $this->get(self::URL.'?status=active&sort=code&dir=desc')->assertInertia(fn (Assert $page) => $page->where('categories.data.0.code', 'CODE_25'));
        $this->get(self::URL.'?sort=id;drop')->assertInertia(fn (Assert $page) => $page->where('filters.sort', 'name'));
    }

    public function test_an_audit_failure_rolls_the_write_back(): void
    {
        DB::unprepared("CREATE TRIGGER stop_expense_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'expense_category' BEGIN SELECT RAISE(ABORT, 'test'); END");
        $this->post(self::URL, ['code' => 'LOST', 'name' => 'x'])->assertServerError();
        $this->assertDatabaseCount('expense_categories', 1);
    }

    public function test_the_database_guards_clinic_code_and_deletes(): void
    {
        $columns = array_column(DB::select('PRAGMA table_info(expense_categories)'), 'name');
        $this->assertSame(['id', 'clinic_id', 'code', 'name', 'is_active'], $columns);
        $query = fn () => DB::table('expense_categories')->where('id', $this->other);
        foreach ([
            fn () => DB::table('expense_categories')->insert(['clinic_id' => 51, 'code' => 'RENT', 'name' => 'x']),
            fn () => DB::table('expense_categories')->insert(['clinic_id' => 51, 'code' => 'lower', 'name' => 'x']),
            fn () => DB::table('expense_categories')->insert(['clinic_id' => 999, 'code' => 'OK', 'name' => 'x']),
            fn () => $query()->update(['clinic_id' => 50]),
            fn () => $query()->update(['code' => 'MOVED']),
            fn () => $query()->delete(),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('The database accepted an invalid write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('expense_categories', 1);
            }
        }
    }

    public function test_the_seeder_adds_each_active_clinic_once_with_audit_and_not_in_production(): void
    {
        $this->seed(ExpenseCategorySeeder::class);
        $this->seed(ExpenseCategorySeeder::class);
        $active = DB::table('clinics')->where('status', 'active')->count();
        // Clinic 51 already had RENT, which is left as it was.
        $this->assertDatabaseCount('expense_categories', $active * 8);
        $this->assertDatabaseHas('expense_categories', ['id' => $this->other, 'name' => 'Other clinic rent']);
        $this->assertSame($active * 8 - 1, AuditLog::where('action', 'clinic.expense_category_created')->count());

        DB::unprepared('DROP TRIGGER expense_categories_no_delete');
        DB::table('expense_categories')->delete();
        $this->app->detectEnvironment(fn () => 'production');
        app(ExpenseCategorySeeder::class)->setContainer($this->app)->__invoke();
        $this->assertDatabaseCount('expense_categories', 0);
    }

    // Table 120 expense_category_translations.

    private function languages(string ...$codes): void
    {
        foreach ($codes as $code) {
            DB::table('locales')->insertOrIgnore(['code' => $code, 'english_name' => $code, 'text_direction' => $code === 'en' ? 'LTR' : 'RTL', 'is_active' => true]);
            DB::table('clinic_supported_locales')->updateOrInsert(['clinic_id' => 50, 'locale_code' => $code], ['is_enabled' => true, 'is_default' => $code === 'en']);
        }
    }

    /** @return list<array{0: string, 1: string|null, 2: string|null}> */
    private function translationAudit(): array
    {
        return array_values(AuditLog::where('entity_type', 'expense_category_translation')->orderBy('id')->get()->map(function (AuditLog $log): array {
            $this->assertSame(50, $log->clinic_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $change = DB::table('audit_log_changes')->where('audit_log_id', $log->id)->first(['old_value', 'new_value']);

            return [$log->action, $change?->old_value, $change?->new_value];
        })->all());
    }

    public function test_translations_are_added_changed_removed_restored_and_audited(): void
    {
        $this->languages('en', 'fa-AF');
        $this->post(self::URL, ['code' => 'RENT', 'name' => 'Rent', 'translations' => ['fa-AF' => '  کرایه ', 'en' => '']])->assertSessionHasNoErrors();
        $category = ExpenseCategory::query()->where('clinic_id', 50)->sole();
        $url = self::URL.'/'.$category->id;
        $names = fn () => DB::table('expense_category_translations')->where('category_id', $category->id)->whereNull('deleted_at')->pluck('display_name', 'locale_code')->all();
        $this->assertSame(['fa-AF' => 'کرایه'], $names());

        $this->put($url, ['name' => 'Rent', 'translations' => ['fa-AF' => 'کرایه دفتر']])->assertSessionHasNoErrors();
        $this->put($url, ['name' => 'Rent'])->assertSessionHasNoErrors();
        $this->assertSame(['fa-AF' => 'کرایه دفتر'], $names());
        $this->put($url, ['name' => 'Rent', 'translations' => ['fa-AF' => '']])->assertSessionHasNoErrors();
        $this->assertSame([], $names());
        $this->put($url, ['name' => 'Rent', 'translations' => ['fa-AF' => 'اجاره']])->assertSessionHasNoErrors();
        $this->assertSame(['fa-AF' => 'اجاره'], $names());
        $this->assertDatabaseCount('expense_category_translations', 1);

        $this->assertSame([
            ['clinic.expense_category_translation_created', null, 'کرایه'],
            ['clinic.expense_category_translation_updated', 'کرایه', 'کرایه دفتر'],
            ['clinic.expense_category_translation_removed', 'کرایه دفتر', null],
            ['clinic.expense_category_translation_created', null, 'اجاره'],
        ], $this->translationAudit());
    }

    public function test_a_missing_translation_falls_back_and_names_are_searched(): void
    {
        $this->languages('en', 'fa-AF', 'ps-AF');
        DB::table('clinics')->where('id', 50)->update(['default_locale_code' => 'fa-AF']);
        $this->post(self::URL, ['code' => 'RENT', 'name' => 'Rent', 'translations' => ['fa-AF' => 'کرایه']])->assertSessionHasNoErrors();
        $this->post(self::URL, ['code' => 'OTHER', 'name' => 'Other'])->assertSessionHasNoErrors();

        // The reader's language (en) has none: the default language is used, then the category's own name.
        $this->get(self::URL.'?sort=code')->assertInertia(fn (Assert $page) => $page
            ->where('categories.data.0.display_name', 'Other')
            ->where('categories.data.1.display_name', 'کرایه')
            ->where('categories.data.1.name', 'Rent')
            ->where('categories.data.1.translations', ['fa-AF' => 'کرایه'])
            ->has('locales', 3));
        $this->get(self::URL.'?q='.urlencode('کرا'))->assertInertia(fn (Assert $page) => $page->where('categories.total', 1));
        $this->get(self::URL.'?sort=name&dir=desc')->assertInertia(fn (Assert $page) => $page->where('categories.data.0.code', 'RENT'));

        DB::table('expense_category_translations')->update(['deleted_at' => now()]);
        $this->get(self::URL.'?sort=code')->assertInertia(fn (Assert $page) => $page->where('categories.data.1.display_name', 'Rent'));
        $this->get(self::URL.'?q='.urlencode('کرا'))->assertInertia(fn (Assert $page) => $page->where('categories.total', 0));
    }

    public function test_translations_are_refused_for_other_languages_clinics_and_users(): void
    {
        $this->languages('en', 'fa-AF');
        DB::table('clinic_supported_locales')->where(['clinic_id' => 50, 'locale_code' => 'ps-AF'])->delete();
        foreach (['ps-AF' => 'x', 'zz' => 'x'] as $locale => $name) {
            $this->post(self::URL, ['code' => 'RENT', 'name' => 'Rent', 'translations' => [$locale => $name]])->assertSessionHasErrors('translations');
        }
        $this->post(self::URL, ['code' => 'RENT', 'name' => 'Rent', 'translations' => ['fa-AF' => str_repeat('a', 161)]])->assertSessionHasErrors('translations.fa-AF');
        $this->post(self::URL, ['code' => 'RENT', 'name' => 'Rent', 'translations' => 'x'])->assertSessionHasErrors('translations');
        $this->assertDatabaseMissing('expense_categories', ['clinic_id' => 50]);

        // Another clinic's category cannot be linked, and its names are not shown here.
        ExpenseCategoryTranslation::factory()->create(['clinic_id' => 51, 'category_id' => $this->other]);
        $this->put(self::URL.'/'.$this->other, ['name' => 'Hijack', 'translations' => ['fa-AF' => 'x']])->assertNotFound();
        $this->put('/clinic/51/expense-categories/'.$this->other, ['name' => 'Hijack', 'translations' => ['en' => 'x']])->assertForbidden();
        $this->get('/clinic/51/expense-categories')->assertForbidden();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->has('categories.data', 0));
        $this->assertDatabaseCount('expense_category_translations', 1);

        $mine = ExpenseCategory::factory()->create(['clinic_id' => 50]);
        $this->revoke(Permission::UPDATE_EXPENSE_CATEGORIES);
        $this->put(self::URL.'/'.$mine->id, ['name' => $mine->name, 'translations' => ['fa-AF' => 'x']])->assertForbidden();
        $this->assertDatabaseCount('expense_category_translations', 1);
    }

    public function test_the_database_guards_translations_and_an_audit_failure_rolls_back(): void
    {
        $this->languages('en', 'fa-AF');
        $mine = ExpenseCategory::factory()->create(['clinic_id' => 50]);
        $row = ['clinic_id' => 50, 'category_id' => $mine->id, 'locale_code' => 'fa-AF', 'display_name' => 'x'];
        DB::table('expense_category_translations')->insert($row);
        foreach ([
            fn () => DB::table('expense_category_translations')->insert($row),
            fn () => DB::table('expense_category_translations')->insert([...$row, 'locale_code' => 'en', 'category_id' => $this->other]),
            fn () => DB::table('expense_category_translations')->insert([...$row, 'locale_code' => 'zz']),
            fn () => DB::table('expense_category_translations')->insert([...$row, 'locale_code' => 'en', 'display_name' => ' ']),
            fn () => DB::table('expense_category_translations')->update(['locale_code' => 'en']),
            fn () => DB::table('expense_category_translations')->delete(),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('The database accepted an invalid translation.');
            } catch (QueryException) {
                $this->assertDatabaseCount('expense_category_translations', 1);
            }
        }

        DB::unprepared("CREATE TRIGGER stop_translation_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'expense_category_translation' BEGIN SELECT RAISE(ABORT, 'test'); END");
        $this->post(self::URL, ['code' => 'ROLLED', 'name' => 'Rolled', 'translations' => ['fa-AF' => 'x']])->assertServerError();
        $this->assertDatabaseMissing('expense_categories', ['code' => 'ROLLED']);
    }

    public function test_the_seeder_adds_translations_once_for_enabled_languages(): void
    {
        $this->languages('fa-AF', 'ps-AF');
        $this->seed(ExpenseCategorySeeder::class);
        $this->seed(ExpenseCategorySeeder::class);
        $this->assertSame(16, DB::table('expense_category_translations')->where('clinic_id', 50)->count());
    }
}
