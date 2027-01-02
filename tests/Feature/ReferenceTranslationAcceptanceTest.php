<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Countries\Country;
use App\Models\Currencies\Currency;
use App\Models\IdentityDocumentTypes\IdentityDocumentType;
use App\Models\LicenseTypes\LicenseType;
use App\Models\TaxCodes\TaxCode;
use App\Models\Users\User;
use App\Services\CatalogTranslations\CatalogTranslations;
use App\Services\CatalogTranslations\TypeTranslations;
use App\Services\IdentityDocumentTypes\IdentityDocumentTypeTranslationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** P02 acceptance across the five translation tables: access, limits, removal, fallback, audit. */
class ReferenceTranslationAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    /** table => [page, parent table, parent key column, name limit] */
    private const TABLES = [
        'country_translations' => ['countries', 'countries', 'country_code', 160],
        'currency_translations' => ['currencies', 'currencies', 'currency_code', 120],
        'license_type_translations' => ['license-types', 'license_types', 'license_type_id', 180],
        'identity_document_type_translations' => ['identity-document-types', 'identity_document_types', 'document_type_id', 160],
        'tax_code_translations' => ['tax-codes', 'tax_codes', 'tax_code_id', 140],
    ];

    private User $owner;

    /** @var array<string, int|string> */
    private array $parents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        config(['master_data.open_access' => false]);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);

        DB::table('locales')->insert([
            ['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true],
            ['code' => 'fa', 'english_name' => 'Persian', 'text_direction' => 'RTL', 'is_active' => true],
            ['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true],
        ]);
        DB::table('countries')->insert(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Canonical country', 'is_active' => true]);
        DB::table('currencies')->insert(['code' => 'AFN', 'english_name' => 'Canonical currency', 'minor_units' => 2, 'is_active' => true]);
        $this->parents = [
            'country_translations' => 'AF',
            'currency_translations' => 'AFN',
            'license_type_translations' => DB::table('license_types')->insertGetId(['country_code' => 'AF', 'code' => 'DENTAL', 'name' => 'Canonical licence', 'applies_to' => 'practitioner']),
            'identity_document_type_translations' => DB::table('identity_document_types')->insertGetId(['country_code' => 'AF', 'code' => 'ID', 'name' => 'Canonical document']),
            'tax_code_translations' => DB::table('tax_codes')->insertGetId(['country_code' => 'AF', 'code' => 'VAT', 'description' => 'Canonical tax', 'rate_percent' => '10', 'effective_from' => '2026-01-01']),
        ];
    }

    /** @return array<string, array{string}> */
    public static function tables(): array
    {
        return array_combine(array_keys(self::TABLES), array_map(fn (string $table): array => [$table], array_keys(self::TABLES)));
    }

    #[DataProvider('tables')]
    public function test_only_permitted_users_write_and_service_refusals_are_recorded(string $table): void
    {
        $url = $this->url($table);

        $this->put($url, $this->payload($table, 'x'))->assertRedirect(route('login'));
        $plain = User::factory()->create();
        $this->actingAs($plain)->put($url, $this->payload($table, 'x'))->assertForbidden();
        $this->actingAs(User::factory()->create(['scope' => 'clinic']))->put($url, $this->payload($table, 'x'))->assertForbidden();

        // The local open-access switch does not allow translation writes.
        config(['master_data.open_access' => true]);
        $this->actingAs($plain)->put($url, $this->payload($table, 'x'))->assertForbidden();
        $refused = fn () => AuditLog::query()->where('action', rtrim($table, 's').'.write_refused');
        $this->assertSame(3, $refused()->count(), 'each refused request by a signed-in user is recorded');

        $this->actingAs($plain);
        try {
            $this->callService($table, 'x');
            $this->fail('The service accepted a user without the permission.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
        $this->assertDatabaseCount($table, 0);
        $this->assertSame(4, $refused()->count());
        $log = $refused()->orderByDesc('id')->firstOrFail();
        $this->assertSame(['failure', $plain->id, (string) $this->parents[$table]], [$log->result, (int) $log->actor_id, $log->entity_id]);
    }

    #[DataProvider('tables')]
    public function test_conflicting_creation_does_not_replace_an_existing_translation(string $table): void
    {
        $this->actingAs($this->owner);
        $this->put($this->url($table), $this->payload($table, 'First'))->assertSessionHasNoErrors();
        $new = $this->payload($table, 'Second');
        if ($table === 'identity_document_type_translations') {
            $new['translations'][0]['action'] = 'create';
            unset($new['translations'][0]['expected_name']);
        } else {
            $new['expected'] = ['fa-AF' => is_string($new['translations']['fa-AF']) ? '' : []];
        }
        $this->putJson($this->url($table), $new)->assertUnprocessable();
        $this->assertDatabaseHas($table, ['locale_code' => 'fa-AF', 'display_name' => 'First']);
    }

    #[DataProvider('tables')]
    public function test_before_and_after_values_are_signed_and_append_only(string $table): void
    {
        $this->actingAs($this->owner);
        foreach (['اول', 'دوم', ''] as $name) {
            $this->put($this->url($table), $this->payload($table, $name))->assertSessionHasNoErrors();
        }

        $changes = DB::table('audit_log_changes')->where('field', 'display_name')->orderBy('audit_log_id')
            ->get(['old_value', 'new_value', 'integrity_hash']);
        $this->assertSame([[null, 'اول'], ['اول', 'دوم'], ['دوم', null]], $changes->map(fn (object $row): array => [$row->old_value, $row->new_value])->all());
        $this->assertSame(3, $changes->pluck('integrity_hash')->filter(fn (string $hash): bool => strlen($hash) === 64)->count());

        foreach ([
            fn () => DB::table('audit_log_changes')->update(['new_value' => 'x']),
            fn () => DB::table('audit_log_changes')->delete(),
        ] as $tamper) {
            try {
                DB::transaction($tamper);
                $this->fail('An audit change was altered.');
            } catch (QueryException) {
                $this->assertDatabaseCount('audit_log_changes', 3);
            }
        }
    }

    #[DataProvider('tables')]
    public function test_the_database_itself_refuses_blank_and_over_long_names(string $table): void
    {
        [, , $key, $limit] = self::TABLES[$table];
        $row = [$key => $this->parents[$table], 'locale_code' => 'fa-AF'];

        foreach (['   ', str_repeat('ا', $limit + 1)] as $name) {
            try {
                DB::transaction(fn () => DB::table($table)->insert([...$row, 'display_name' => $name]));
                $this->fail('The database accepted an invalid name.');
            } catch (QueryException) {
                $this->assertDatabaseCount($table, 0);
            }
        }
        DB::table($table)->insert([...$row, 'display_name' => str_repeat('ا', $limit)]);
        $this->expectException(QueryException::class);
        DB::table($table)->update(['display_name' => '']);
    }

    #[DataProvider('tables')]
    public function test_name_limits_count_characters_and_hidden_characters_are_refused(string $table): void
    {
        $limit = self::TABLES[$table][3];
        $this->actingAs($this->owner);

        $this->putJson($this->url($table), $this->payload($table, str_repeat('ا', $limit + 1)))->assertUnprocessable();
        $this->putJson($this->url($table), $this->payload($table, "نام\u{202E}"))->assertUnprocessable();
        $this->assertDatabaseCount($table, 0);
        $this->put($this->url($table), $this->payload($table, str_repeat('ا', $limit)))->assertSessionHasNoErrors();
        $this->assertDatabaseCount($table, 1);
    }

    #[DataProvider('tables')]
    public function test_fallback_and_removal_leave_the_parent_untouched(string $table): void
    {
        [, $parent] = self::TABLES[$table];
        $before = (array) DB::table($parent)->first();
        $this->actingAs($this->owner);
        $url = $this->url($table);
        $this->put($url, $this->payload($table, 'پایه', 'fa'))->assertSessionHasNoErrors();
        $this->put($url, $this->payload($table, 'دری'))->assertSessionHasNoErrors();

        $this->assertSame('دری', $this->shown($table));
        $this->put($url, $this->payload($table, ''))->assertSessionHasNoErrors();
        $this->assertSame('پایه', $this->shown($table), 'base language after removing the exact one');
        $this->put($url, $this->payload($table, '', 'fa'))->assertSessionHasNoErrors();
        $this->assertNull($this->shown($table), 'no translation left, so the canonical name is shown');

        $this->assertDatabaseMissing($table, ['deleted_at' => null]);
        $this->assertSame($before, (array) DB::table($parent)->first());
        $this->assertSame(2, AuditLog::query()->where('action', rtrim($table, 's').'.removed')->where('actor_id', $this->owner->id)->count());
    }

    #[DataProvider('tables')]
    public function test_an_audit_failure_rolls_the_translation_back(string $table): void
    {
        $this->actingAs($this->owner);
        config(['audit.key' => null, 'app.key' => null]);

        try {
            $this->callService($table, 'نام');
            $this->fail('Saved without an audit record.');
        } catch (RuntimeException) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    private function url(string $table): string
    {
        return '/platform/master-data/'.self::TABLES[$table][0].'/'.$this->parents[$table].'/translations';
    }

    /** @return array<string, mixed> */
    private function payload(string $table, string $name, string $locale = 'fa-AF'): array
    {
        if ($table === 'identity_document_type_translations') {
            $current = DB::table($table)->where('locale_code', $locale)->first();
            $change = $current === null ? ['action' => 'create'] : [
                'action' => $name === '' ? 'remove' : 'update',
                'expected_name' => $current->display_name,
            ];
            if ($name !== '') {
                $change['display_name'] = $name;
            }

            return ['translations' => [['locale_code' => $locale] + $change]];
        }

        $plain = in_array($table, ['country_translations', 'currency_translations'], true);

        return ['translations' => [$locale => $plain ? $name : ['display_name' => $name, 'help_text' => '']]];
    }

    private function callService(string $table, string $name): void
    {
        $record = match ($table) {
            'country_translations' => Country::query()->findOrFail('AF'),
            'currency_translations' => Currency::query()->findOrFail('AFN'),
            'license_type_translations' => LicenseType::query()->findOrFail($this->parents[$table]),
            'identity_document_type_translations' => IdentityDocumentType::query()->findOrFail($this->parents[$table]),
            default => TaxCode::query()->findOrFail($this->parents[$table]),
        };
        if ($record instanceof IdentityDocumentType) {
            app(IdentityDocumentTypeTranslationService::class)->sync($record, $this->payload($table, $name)['translations']);

            return;
        }
        $service = $record instanceof Country || $record instanceof Currency ? CatalogTranslations::class : TypeTranslations::class;

        app($service)->update($record, $this->payload($table, $name)['translations']);
    }

    /** The translated name the services give a Dari reader, or null for the canonical name. */
    private function shown(string $table): ?string
    {
        $id = $this->parents[$table];
        app()->setLocale('fa-AF');
        if ($table === 'identity_document_type_translations') {
            return app(IdentityDocumentTypeTranslationService::class)->forPage('AF', [(int) $id], 'fa-AF')['localized'][$id]['display_name'] ?? null;
        }
        if (in_array($table, ['country_translations', 'currency_translations'], true)) {
            $record = $table === 'country_translations' ? Country::query()->findOrFail($id) : Currency::query()->findOrFail($id);
            $name = app(CatalogTranslations::class)->forPage($record, [$id => 'canonical'])['displayNames'][$id];

            return $name === 'canonical' ? null : $name;
        }

        $record = match ($table) {
            'license_type_translations' => new LicenseType,
            default => new TaxCode,
        };

        return app(TypeTranslations::class)->forPage($record, [(int) $id], 'fa-AF')['localized'][$id]['display_name'] ?? null;
    }
}
