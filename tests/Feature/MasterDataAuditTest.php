<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Countries\Country;
use App\Models\Currencies\Currency;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\AdministrativeAreas\AdministrativeAreaService;
use App\Services\AdministrativeAreas\AdministrativeAreaTranslationService;
use App\Services\Audit\AuditTrail;
use App\Services\CatalogTranslations\CatalogTranslations;
use App\Services\CatalogTranslations\TypeTranslations;
use App\Services\Countries\CountryService;
use App\Services\CountryLocales\CountryLocaleService;
use App\Services\Currencies\CurrencyService;
use App\Services\IdentityDocumentTypes\IdentityDocumentTypeService;
use App\Services\IdentityDocumentTypes\IdentityDocumentTypeTranslationService;
use App\Services\LicenseTypes\LicenseTypeService;
use App\Services\Locales\LocaleService;
use App\Services\Permissions\PermissionCatalog;
use App\Services\PublicHolidays\PublicHolidayService;
use App\Services\TaxCodes\TaxCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

/** P01 audit events, and the permission needed to change countries. */
class MasterDataAuditTest extends TestCase
{
    use RefreshDatabase;

    private const COUNTRIES = '/platform/master-data/countries';

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->actor = User::factory()->create();
        $this->actingAs($this->actor);
    }

    public function test_country_writes_need_a_role_grant_even_with_open_access(): void
    {
        config(['master_data.open_access' => true]);
        $input = ['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true];

        $this->post(self::COUNTRIES, $input)->assertForbidden();
        $this->get(self::COUNTRIES)->assertInertia(fn ($page) => $page->where('canMutate', false));
        $this->assertDatabaseCount('countries', 0);
        $this->assertSame([], $this->actions());

        $this->grantMasterData($this->actor);

        $this->post(self::COUNTRIES, $input)->assertRedirect()->assertSessionHasNoErrors();
        $this->put(self::COUNTRIES.'/AF', ['iso3' => 'AFG', 'english_name' => 'Afghan', 'is_active' => true])->assertSessionHasNoErrors();
        $this->patch(self::COUNTRIES.'/AF/status', ['is_active' => false])->assertSessionHasNoErrors();
        $this->get(self::COUNTRIES)->assertInertia(fn ($page) => $page->where('canMutate', true));
        $this->get(self::COUNTRIES.'/export/pdf')->assertForbidden();

        $this->assertSame(['country.created', 'country.updated', 'country.deactivated'], $this->actions());
        $log = AuditLog::query()->where('action', 'country.created')->sole();
        $this->assertSame($this->actor->id, (int) $log->actor_id);
        $this->assertSame(['country', 'AF', 'platform', 'web'], [$log->entity_type, $log->entity_id, $log->scope, $log->source]);
        $this->assertTrue(app(AuditTrail::class)->verify($log));
    }

    public function test_an_inactive_user_with_the_grant_cannot_change_countries(): void
    {
        config(['master_data.open_access' => false]);
        $user = User::factory()->create();
        $this->grantMasterData($user);
        $user->forceFill(['is_active' => false])->save();

        $this->assertFalse($user->can('manage-countries'));
    }

    public function test_each_master_table_records_its_changes_once(): void
    {
        app(CountryService::class)->create(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        app(CurrencyService::class)->create(['code' => 'AFN', 'english_name' => 'Afghani', 'symbol' => null, 'minor_units' => 2, 'is_active' => true]);
        app(CurrencyService::class)->deactivate('AFN');
        app(LocaleService::class)->create(['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL']);
        app(LocaleService::class)->create(['code' => 'ps-AF', 'english_name' => 'Pashto', 'text_direction' => 'RTL']);

        $country = Country::query()->findOrFail('AF');
        $dari = Locale::query()->findOrFail('fa-AF');
        $pashto = Locale::query()->findOrFail('ps-AF');
        $this->grantCountryLocalesAndAreas($this->actor);
        $links = app(CountryLocaleService::class);
        $links->add($this->actor, $country, $dari, true);
        $links->add($this->actor, $country, $pashto, false);
        $links->setDefault($this->actor, $country, $pashto, true);
        $links->setDefault($this->actor, $country, $pashto, true); // no change, no record
        $links->remove($this->actor, $country, $dari);

        $area = app(AdministrativeAreaService::class)->create(['country_code' => 'AF', 'level_code' => 'province', 'canonical_name' => 'Kabul']);
        $translations = app(AdministrativeAreaTranslationService::class);
        $translations->sync($area, [['locale_code' => 'fa-AF', 'action' => 'create', 'display_name' => 'کابل']]);
        $translations->sync($area, [['locale_code' => 'fa-AF', 'action' => 'update', 'expected_name' => 'کابل', 'display_name' => 'کابل']]); // no change
        $translations->sync($area, [['locale_code' => 'fa-AF', 'action' => 'update', 'expected_name' => 'کابل', 'display_name' => 'کابل ولایت']]);
        $translations->sync($area, [['locale_code' => 'fa-AF', 'action' => 'remove', 'expected_name' => 'کابل ولایت']]);

        app(LicenseTypeService::class)->create(['country_code' => 'AF', 'code' => 'DENTAL', 'name' => 'Dental licence', 'applies_to' => 'practitioner']);
        app(IdentityDocumentTypeService::class)->create(['country_code' => 'AF', 'code' => 'TAZKIRA', 'name' => 'Tazkira']);

        $holidays = app(PublicHolidayService::class);
        $input = ['country_code' => 'AF', 'administrative_area_id' => null, 'holiday_date' => '2026-08-19', 'name' => 'Independence Day'];
        $holiday = $holidays->create($input);
        $holidays->update($holiday->id, $input); // no change
        $holidays->cancel($holiday->id);

        $taxes = app(TaxCodeService::class);
        $tax = $taxes->create(['country_code' => 'AF', 'code' => 'VAT', 'description' => 'VAT', 'rate_percent' => '10', 'effective_from' => '2026-01-01']);
        $taxes->addVersion($tax->id, ['rate_percent' => '12', 'effective_from' => '2027-01-01']);

        $this->assertSame([
            'country.created',
            'currency.created', 'currency.deactivated',
            'locale.created', 'locale.created',
            'country_locale.added', 'country_locale.added',
            'country_locale.default_unset', 'country_locale.default_set',
            'country_locale.removed',
            'administrative_area.created',
            'administrative_area_translation.created', 'administrative_area_translation.updated', 'administrative_area_translation.removed',
            'license_type.created',
            'identity_document_type.created',
            'public_holiday.created', 'public_holiday.cancelled',
            'tax_code.created', 'tax_code.closed', 'tax_code.created',
        ], $this->actions());
        $this->assertSame(0, AuditLog::query()->where('actor_id', '!=', $this->actor->id)->count());
    }

    public function test_rejected_changes_leave_no_record_and_an_audit_failure_rolls_the_change_back(): void
    {
        $service = app(CurrencyService::class);
        $input = ['code' => 'AFN', 'english_name' => 'Afghani', 'symbol' => null, 'minor_units' => 2, 'is_active' => true];

        try {
            $service->create([...$input, 'english_name' => "Afg\u{202E}hani"]);
            $this->fail('A direction-override character was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('english_name', $exception->errors());
        }
        $this->assertSame([], $this->actions());

        config(['audit.key' => null, 'app.key' => null]);
        try {
            $service->create($input);
            $this->fail('The change was kept without an audit record.');
        } catch (RuntimeException) {
            $this->assertSame(0, Currency::query()->count());
        }
    }

    public function test_hidden_direction_overrides_are_rejected_in_country_and_locale_names(): void
    {
        foreach ([
            fn () => app(CountryService::class)->create(['iso2' => 'AF', 'iso3' => null, 'english_name' => 'Afg‮', 'is_active' => true]),
            fn () => app(LocaleService::class)->create(['code' => 'fa-AF', 'english_name' => 'Dari', 'native_name' => 'Da‮', 'text_direction' => 'RTL']),
        ] as $write) {
            try {
                $write();
                $this->fail('A direction-override character was accepted.');
            } catch (ValidationException $exception) {
                $this->assertCount(1, $exception->errors());
            }
        }
        $this->assertSame([], $this->actions());
    }

    public function test_the_configured_owner_can_maintain_master_data_without_a_role(): void
    {
        config(['master_data.open_access' => false, 'role-permissions.owner_user_id' => $this->actor->id]);
        $input = ['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true];

        $this->post(self::COUNTRIES, $input)->assertRedirect()->assertSessionHasNoErrors();
        $this->get(self::COUNTRIES)->assertInertia(fn ($page) => $page->where('canMutate', true)
            ->where('can.manageMasterData', true));
        $this->get('/platform/master-data/currencies')->assertOk();
        $this->get(self::COUNTRIES.'/export/pdf')->assertOk()->assertHeader('content-type', 'application/pdf');

        $this->actingAs(User::factory()->create());
        $this->get(self::COUNTRIES.'/export/pdf')->assertForbidden();
        $this->get(self::COUNTRIES)->assertForbidden();
        $this->put(self::COUNTRIES.'/AF', $input)->assertForbidden();

        $this->actor->forceFill(['is_active' => false])->save();
        $this->assertFalse($this->actor->can('manage-countries'));
        $this->assertFalse($this->actor->can('manage-master-data'));
    }

    public function test_country_translations_need_the_country_write_permission(): void
    {
        config(['master_data.open_access' => true]);
        $this->seedTranslationParents();
        $input = ['translations' => ['fa-AF' => 'افغانستان']];

        $this->put(self::COUNTRIES.'/AF/translations', $input)->assertForbidden();
        $this->assertDatabaseCount('country_translations', 0);

        $this->grantMasterData($this->actor);
        $this->put(self::COUNTRIES.'/AF/translations', $input)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('country_translations', 1);
    }

    public function test_all_five_translation_tables_record_create_change_and_removal_once(): void
    {
        config(['role-permissions.owner_user_id' => $this->actor->id]);
        $this->seedTranslationParents();
        $license = app(LicenseTypeService::class)->create(['country_code' => 'AF', 'code' => 'DENTAL', 'name' => 'Dental licence', 'applies_to' => 'practitioner']);
        $document = app(IdentityDocumentTypeService::class)->create(['country_code' => 'AF', 'code' => 'TAZKIRA', 'name' => 'Tazkira']);
        $tax = app(TaxCodeService::class)->create(['country_code' => 'AF', 'code' => 'VAT', 'description' => 'VAT', 'rate_percent' => '10', 'effective_from' => '2026-01-01']);
        $before = count($this->actions());
        $records = [
            'country_translation' => Country::query()->findOrFail('AF'),
            'currency_translation' => Currency::query()->findOrFail('AFN'),
        ];
        $types = ['license_type_translation' => $license, 'identity_document_type_translation' => $document, 'tax_code_translation' => $tax];

        foreach ($records as $record) {
            foreach (['نام', 'نام', 'نام نو', ''] as $name) {
                app(CatalogTranslations::class)->update($record, ['fa-AF' => $name]);
            }
        }
        foreach ($types as $record) {
            if ($record === $document) {
                foreach ([
                    ['action' => 'create', 'display_name' => 'نام'],
                    ['action' => 'update', 'expected_name' => 'نام', 'display_name' => 'نام'],
                    ['action' => 'update', 'expected_name' => 'نام', 'display_name' => 'نام', 'help_text' => 'راهنما'],
                    ['action' => 'remove', 'expected_name' => 'نام', 'expected_help' => 'راهنما'],
                ] as $change) {
                    app(IdentityDocumentTypeTranslationService::class)->sync($document, [['locale_code' => 'fa-AF'] + $change]);
                }

                continue;
            }
            foreach ([['نام', ''], ['نام', ''], ['نام', 'راهنما'], ['', '']] as [$name, $help]) {
                app(TypeTranslations::class)->update($record, ['fa-AF' => ['display_name' => $name, 'help_text' => $help]]);
            }
        }

        $expected = [];
        foreach ([...array_keys($records), ...array_keys($types)] as $entity) {
            array_push($expected, "{$entity}.created", "{$entity}.updated", "{$entity}.removed");
        }
        $this->assertSame($expected, array_slice($this->actions(), $before));

        // A new tax version copies the translations, and each copy is recorded.
        app(TypeTranslations::class)->update($tax, ['fa-AF' => ['display_name' => 'مالیه', 'help_text' => '']]);
        app(TaxCodeService::class)->addVersion($tax->id, ['rate_percent' => '12', 'effective_from' => '2027-01-01']);
        $this->assertSame(2, AuditLog::query()->where('action', 'tax_code_translation.created')->where('entity_id', 'like', '%:fa-AF')
            ->where('id', '>', AuditLog::query()->where('action', 'tax_code_translation.removed')->value('id'))->count());
    }

    private function seedTranslationParents(): void
    {
        app(CountryService::class)->create(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        app(CurrencyService::class)->create(['code' => 'AFN', 'english_name' => 'Afghani', 'symbol' => null, 'minor_units' => 2, 'is_active' => true]);
        app(LocaleService::class)->create(['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL']);
    }

    private function grantMasterData(User $user): void
    {
        app(PermissionCatalog::class)->sync(true);
        $role = DB::table('roles')->insertGetId(['code' => 'master_data_'.$user->id, 'name' => 'Master data', 'scope' => 'platform', 'is_system' => false]);
        DB::table('role_permissions')->insert(['role_id' => $role,
            'permission_id' => DB::table('permissions')->where('code', Permission::MANAGE_MASTER_DATA)->value('id')]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
        request()->attributes->remove('platform_access.'.$user->id);
    }

    /** @return list<string> master-data actions in the order recorded */
    private function actions(): array
    {
        return AuditLog::query()->where('action', 'not like', 'auth.%')->where('action', 'not like', 'permission%')
            ->orderBy('id')->pluck('action')->all();
    }

    /** A platform account holding the three country language permissions. */
    private function grantCountryLocalesAndAreas(User $user): void
    {
        $role = DB::table('roles')->insertGetId(['code' => 'cl_'.$user->id, 'name' => 'Country languages '.$user->id, 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
        foreach ([Permission::VIEW_COUNTRY_LOCALES, Permission::CREATE_COUNTRY_LOCALES, Permission::UPDATE_COUNTRY_LOCALES,
            Permission::VIEW_ADMINISTRATIVE_AREAS, Permission::CREATE_ADMINISTRATIVE_AREAS, Permission::UPDATE_ADMINISTRATIVE_AREAS,
            Permission::VIEW_ADMINISTRATIVE_AREA_TRANSLATIONS, Permission::CREATE_ADMINISTRATIVE_AREA_TRANSLATIONS,
            Permission::UPDATE_ADMINISTRATIVE_AREA_TRANSLATIONS] as $code) {
            $permission = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
    }
}
