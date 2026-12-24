<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Table 089 country_locales: permissions, validation, audit and the list. */
class CountryLocaleAccessTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = [Permission::VIEW_COUNTRY_LOCALES, Permission::CREATE_COUNTRY_LOCALES, Permission::UPDATE_COUNTRY_LOCALES];

    private const BASE = '/platform/master-data/countries/AF/locales';

    private const LIST = '/platform/master-data/country-languages';

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('countries')->insert([
            ['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true],
            ['iso2' => 'PK', 'iso3' => 'PAK', 'english_name' => 'Pakistan', 'is_active' => true],
            ['iso2' => 'DE', 'iso3' => 'DEU', 'english_name' => 'Germany', 'is_active' => false],
        ]);
        DB::table('locales')->insert([
            ['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR'],
            ['code' => 'fa-AF', 'english_name' => 'Dari (Afghanistan)', 'text_direction' => 'RTL'],
            ['code' => 'ps-AF', 'english_name' => 'Pashto (Afghanistan)', 'text_direction' => 'RTL'],
        ]);
    }

    /** @param list<string> $codes */
    private function login(array $codes = self::ALL, string $scope = 'platform'): User
    {
        $user = User::factory()->create(['scope' => $scope]);
        if ($scope !== 'platform') {
            // The database itself refuses a platform role for a clinic account, so it holds no grant at all.
            $this->actingAs($user);

            return $user;
        }
        $role = DB::table('roles')->insertGetId(['code' => 'cl_'.$user->id, 'name' => 'Country languages '.$user->id, 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
        foreach ($codes as $code) {
            $permission = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        $this->actingAs($user);

        return $user;
    }

    private function link(string $country, string $locale, bool $default): void
    {
        DB::table('country_locales')->insert(['country_code' => $country, 'locale_code' => $locale, 'is_default' => $default]);
    }

    /** @return list<string> */
    private function actions(): array
    {
        return array_values(AuditLog::where('action', 'like', 'country_locale.%')->orderBy('id')->pluck('action')->all());
    }

    public function test_each_action_needs_the_view_permission_and_its_own(): void
    {
        $this->link('AF', 'ps-AF', true);
        $calls = [
            Permission::CREATE_COUNTRY_LOCALES => fn () => $this->post(self::BASE, ['locale_code' => 'fa-AF', 'is_default' => false]),
            Permission::UPDATE_COUNTRY_LOCALES => fn () => $this->patch(self::BASE.'/ps-AF/default', ['is_default' => false]),
        ];
        $remove = fn () => $this->delete(self::BASE.'/ps-AF');

        foreach ($calls as $permission => $call) {
            // The action's grant alone is not enough; the view permission alone does nothing but list.
            $this->login([$permission]);
            $call()->assertForbidden();
        }
        $this->login([Permission::VIEW_COUNTRY_LOCALES]);
        $this->getJson(self::LIST)->assertOk();
        foreach ([...array_values($calls), $remove] as $call) {
            $call()->assertForbidden();
        }
        $this->login([Permission::VIEW_COUNTRY_LOCALES, Permission::CREATE_COUNTRY_LOCALES]);
        $calls[Permission::UPDATE_COUNTRY_LOCALES]()->assertForbidden();
        $remove()->assertForbidden();
        $this->login([Permission::VIEW_COUNTRY_LOCALES, Permission::UPDATE_COUNTRY_LOCALES]);
        $calls[Permission::CREATE_COUNTRY_LOCALES]()->assertForbidden();
        $this->assertSame([], $this->actions());
        $this->assertDatabaseCount('country_locales', 1);

        $this->login();
        $calls[Permission::CREATE_COUNTRY_LOCALES]()->assertRedirect()->assertSessionHasNoErrors();
        $calls[Permission::UPDATE_COUNTRY_LOCALES]()->assertRedirect()->assertSessionHasNoErrors();
        $remove()->assertRedirect();
        $this->assertSame(['country_locale.added', 'country_locale.default_unset', 'country_locale.removed'], $this->actions());
    }

    public function test_the_owner_passes_and_the_open_access_switch_clinic_accounts_and_inactive_accounts_do_not(): void
    {
        config(['master_data.open_access' => true]);
        $this->actingAs(User::factory()->create(['scope' => 'platform']));
        $this->getJson(self::LIST)->assertForbidden();
        $this->post(self::BASE, ['locale_code' => 'en', 'is_default' => true])->assertForbidden();

        $this->login(self::ALL, 'clinic');
        $this->getJson(self::LIST)->assertForbidden();
        $this->post(self::BASE, ['locale_code' => 'en', 'is_default' => true])->assertForbidden();

        $inactive = $this->login();
        $inactive->forceFill(['is_active' => false])->save();
        $this->post(self::BASE, ['locale_code' => 'en', 'is_default' => true])->assertForbidden();

        $owner = User::factory()->create(['scope' => 'platform']);
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->actingAs($owner)->post(self::BASE, ['locale_code' => 'en', 'is_default' => true])->assertRedirect();
        $this->assertDatabaseCount('country_locales', 1);
    }

    public function test_invalid_input_is_refused_and_changes_nothing(): void
    {
        $this->login();
        $this->link('AF', 'ps-AF', true);
        $good = ['locale_code' => 'fa-AF', 'is_default' => false];

        foreach ([
            [['locale_code' => ''], 'locale_code'], [['locale_code' => 'xx'], 'locale_code'], [['locale_code' => str_repeat('a', 21)], 'locale_code'],
            [['locale_code' => ['en']], 'locale_code'], [['is_default' => 'maybe'], 'is_default'], [['is_default' => null], 'is_default'],
            [['extra' => 1], 'request'], [['country_code' => 'PK'], 'request'],
        ] as [$override, $field]) {
            $this->post(self::BASE, $override + $good)->assertSessionHasErrors($field);
        }
        $this->post(self::BASE.'?x=1', $good)->assertSessionHasErrors('request');
        $this->post(self::BASE, ['locale_code' => 'fa-AF'])->assertSessionHasErrors('is_default');
        $this->patch(self::BASE.'/ps-AF/default', [])->assertSessionHasErrors('is_default');
        $this->patch(self::BASE.'/ps-AF/default', ['is_default' => 'x'])->assertSessionHasErrors('is_default');
        $this->patch(self::BASE.'/ps-AF/default', ['is_default' => false, 'locale_code' => 'en'])->assertSessionHasErrors('request');
        $this->delete(self::BASE.'/ps-AF', ['x' => 1])->assertSessionHasErrors('request');

        $this->post('/platform/master-data/countries/ZZ/locales', $good)->assertNotFound();
        $this->post('/platform/master-data/countries/af/locales', $good)->assertNotFound();
        $this->assertDatabaseCount('country_locales', 1);
        $this->assertSame([], $this->actions());
    }

    public function test_audit_holds_the_flag_before_and_after_by_codes_and_a_failed_audit_rolls_the_link_back(): void
    {
        $this->login();
        $this->post(self::BASE, ['locale_code' => 'ps-AF', 'is_default' => true])->assertRedirect();
        $this->post(self::BASE, ['locale_code' => 'fa-AF', 'is_default' => true])->assertRedirect();
        $this->patch(self::BASE.'/ps-AF/default', ['is_default' => true])->assertRedirect();
        $this->delete(self::BASE.'/ps-AF')->assertRedirect();

        $this->assertSame(['country_locale.added', 'country_locale.default_unset', 'country_locale.added', 'country_locale.default_unset', 'country_locale.default_set', 'country_locale.removed'], $this->actions());
        $rows = fn (string $action) => DB::table('audit_log_changes')->whereIn('audit_log_id', AuditLog::where('action', $action)->pluck('id'))->orderBy('audit_log_id')->get(['field', 'old_value', 'new_value'])
            ->map(fn ($row) => [$row->field, $row->old_value, $row->new_value])->all();
        $this->assertSame([['is_default', null, '1'], ['is_default', null, '1']], $rows('country_locale.added'));
        $this->assertSame([['is_default', '1', '0'], ['is_default', '1', '0']], $rows('country_locale.default_unset'));
        $this->assertSame([['is_default', '0', '1']], $rows('country_locale.default_set'));
        $this->assertSame([['is_default', '1', null]], $rows('country_locale.removed'));
        $this->assertSame(['AF:ps-AF', 'AF:fa-AF'], AuditLog::where('action', 'country_locale.added')->orderBy('id')->pluck('entity_id')->all());
        $dump = (string) json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()]);
        foreach (['Pashto', 'Dari', 'Afghanistan'] as $name) {
            $this->assertStringNotContainsString($name, $dump);
        }

        DB::unprepared("CREATE TRIGGER stop_link_audit BEFORE INSERT ON audit_logs WHEN NEW.action = 'country_locale.added' BEGIN SELECT RAISE(ABORT, 'test'); END");
        $before = DB::table('country_locales')->count();
        $this->post(self::BASE, ['locale_code' => 'en', 'is_default' => false])->assertServerError();
        $this->assertSame($before, DB::table('country_locales')->count());
    }

    public function test_the_page_gets_its_data_by_permission_and_a_user_without_access_sees_the_forbidden_page(): void
    {
        $this->link('AF', 'ps-AF', true);
        $this->link('PK', 'en', true);
        $this->withoutVite();

        $this->login([Permission::VIEW_COUNTRY_LOCALES]);
        $this->get(self::LIST)->assertOk()->assertInertia(fn ($page) => $page->component('platform/master-data/country-languages/index')
            ->where('links.total', 2)->where('links.data.0.is_default', true)->where('links.data.0.locale_active', true)
            ->where('abilities', ['view' => true, 'create' => false, 'update' => false])->where('countries', [])->has('locales', 3)
            ->where('writeBase', '/platform/master-data/countries')->where('base', self::LIST)->where('can.viewCountryLocales', true));

        $this->login();
        $this->get(self::LIST.'?q=pakistan&default=yes')->assertInertia(fn ($page) => $page->where('links.total', 1)->where('filters.q', 'pakistan')
            ->has('countries', 3)->where('countries.0', ['iso2' => 'AF', 'english_name' => 'Afghanistan'])->where('abilities.update', true));

        $this->login([Permission::CREATE_COUNTRY_LOCALES]);
        $this->get(self::LIST)->assertForbidden()->assertInertia(fn ($page) => $page->component('errors/forbidden'));
        $this->getJson(self::LIST)->assertForbidden();
    }

    public function test_a_removed_link_comes_back_only_with_the_create_permission_and_never_as_the_default(): void
    {
        $this->link('AF', 'ps-AF', true);
        $this->link('AF', 'fa-AF', false);
        $this->login();
        $this->delete(self::BASE.'/ps-AF')->assertRedirect();
        $this->assertSame([], DB::table('country_locales')->where(['country_code' => 'AF', 'is_default' => 1])->pluck('locale_code')->all());

        // A holder of update (and view) cannot restore it: restoring is adding, which is the create permission.
        $this->login([Permission::VIEW_COUNTRY_LOCALES, Permission::UPDATE_COUNTRY_LOCALES]);
        $this->post(self::BASE, ['locale_code' => 'ps-AF', 'is_default' => true])->assertForbidden();
        $this->assertDatabaseMissing('country_locales', ['country_code' => 'AF', 'locale_code' => 'ps-AF']);

        // With create it returns as an ordinary link; the default is chosen again on purpose.
        $this->login([Permission::VIEW_COUNTRY_LOCALES, Permission::CREATE_COUNTRY_LOCALES]);
        $this->post(self::BASE, ['locale_code' => 'ps-AF', 'is_default' => false])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('country_locales')->where(['country_code' => 'AF', 'is_default' => 1])->count());
        $this->assertSame(['country_locale.removed', 'country_locale.added'], $this->actions());
    }

    public function test_a_disabled_language_is_refused_through_the_routes_and_an_inactive_country_is_allowed(): void
    {
        $this->login();
        DB::table('locales')->where('code', 'en')->update(['is_active' => false]);
        $this->post(self::BASE, ['locale_code' => 'en', 'is_default' => false])->assertSessionHasErrors('locale_code');
        $this->post('/platform/master-data/countries/DE/locales', ['locale_code' => 'fa-AF', 'is_default' => true])->assertRedirect()->assertSessionHasNoErrors();
        DB::table('locales')->where('code', 'fa-AF')->update(['is_active' => false]);
        $this->link('DE', 'ps-AF', false);
        $this->patch('/platform/master-data/countries/DE/locales/ps-AF/default', ['is_default' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->patch('/platform/master-data/countries/DE/locales/fa-AF/default', ['is_default' => true])->assertSessionHasErrors('is_default');
        $this->assertSame(['ps-AF'], DB::table('country_locales')->where(['country_code' => 'DE', 'is_default' => 1])->pluck('locale_code')->all());
        $this->assertDatabaseMissing('country_locales', ['country_code' => 'AF', 'locale_code' => 'en']);
    }

    public function test_the_list_searches_filters_sorts_and_pages_with_wildcards_as_text(): void
    {
        $this->link('AF', 'ps-AF', true);
        $this->link('AF', 'fa-AF', false);
        $this->link('AF', 'en', false);
        $this->link('PK', 'en', true);
        $this->link('DE', 'en', true);
        $this->login([Permission::VIEW_COUNTRY_LOCALES]);

        $codes = fn (string $query): array => array_map(
            fn (array $row): string => $row['country_code'].':'.$row['locale_code'],
            $this->getJson(self::LIST.$query)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('data'),
        );
        $this->assertSame(['AF:en', 'AF:fa-AF', 'AF:ps-AF', 'DE:en', 'PK:en'], $codes(''));
        $this->assertSame(['AF:ps-AF', 'DE:en', 'PK:en', 'AF:en', 'AF:fa-AF'], $codes('?sort=default&dir=desc'));
        $this->assertSame(['AF:ps-AF', 'DE:en', 'PK:en'], $codes('?default=yes&sort=locale&dir=desc'));
        $this->assertSame(['AF:en', 'AF:fa-AF'], $codes('?default=no'));
        $this->assertSame(['AF:en', 'DE:en', 'PK:en'], $codes('?locale=en'));
        $this->assertSame(['AF:fa-AF'], $codes('?q=dari'));
        $this->assertSame(['PK:en'], $codes('?q=pakistan'));
        $this->assertSame(['AF:ps-AF'], $codes('?q=ps-A'));
        $this->assertSame([], $codes('?q='.urlencode('%')));
        $this->assertSame([], $codes('?q='.urlencode('_')));

        $page = $this->getJson(self::LIST.'?per_page=10&page=1')->json();
        $this->assertSame([5, 10, 1], [$page['total'], $page['per_page'], $page['current_page']]);
        $first = $this->getJson(self::LIST)->json('data.0');
        $this->assertSame(['country_code', 'country_name', 'country_active', 'locale_code', 'locale_name', 'text_direction', 'locale_active', 'is_default'], array_keys($first));
        foreach (['?per_page=7', '?sort=name', '?dir=up', '?default=maybe', '?page=0', '?q='.str_repeat('a', 101)] as $bad) {
            $this->getJson(self::LIST.$bad)->assertUnprocessable();
        }
    }
}
