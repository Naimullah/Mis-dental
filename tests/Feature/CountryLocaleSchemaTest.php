<?php

namespace Tests\Feature;

use App\Models\Countries\Country;
use App\Models\Countries\CountryLocale;
use Database\Seeders\Reference\CountrySeeder;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Table 089 country_locales: database guards added to the existing keys (the service rules are in CountryLocaleTest). */
class CountryLocaleSchemaTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = 'database/migrations/reference-data/2026_12_22_100000_protect_country_locales.php';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('countries')->insert([
            ['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true],
            ['iso2' => 'PK', 'iso3' => 'PAK', 'english_name' => 'Pakistan', 'is_active' => true],
        ]);
        DB::table('locales')->insert([
            ['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR'],
            ['code' => 'fa-AF', 'english_name' => 'Dari (Afghanistan)', 'text_direction' => 'RTL'],
        ]);
    }

    private function reject(callable $write): void
    {
        try {
            $write();
            $this->fail('Expected the database to refuse the write.');
        } catch (QueryException $error) {
            $this->assertContains((string) $error->getCode(), ['23000', 'HY000']);
        }
    }

    private function links(): Builder
    {
        return DB::table('country_locales');
    }

    public function test_the_default_flag_is_a_real_boolean(): void
    {
        $this->links()->insert(['country_code' => 'AF', 'locale_code' => 'en', 'is_default' => true]);
        $this->links()->insert(['country_code' => 'AF', 'locale_code' => 'fa-AF', 'is_default' => false]);
        $this->links()->insert(['country_code' => 'PK', 'locale_code' => 'en', 'is_default' => 0]);
        // A numeric text such as '1' is stored as the integer 1 by the column's affinity, so it is a valid flag.
        $this->links()->where(['country_code' => 'PK', 'locale_code' => 'en'])->update(['is_default' => '1']);
        $this->links()->where(['country_code' => 'PK', 'locale_code' => 'en'])->update(['is_default' => 0]);

        foreach ([2, -1, 'yes', 1.5] as $bad) {
            $this->reject(fn () => $this->links()->insert(['country_code' => 'PK', 'locale_code' => 'fa-AF', 'is_default' => $bad]));
            $this->reject(fn () => $this->links()->where(['country_code' => 'PK', 'locale_code' => 'en'])->update(['is_default' => $bad]));
        }
        $this->reject(fn () => $this->links()->insert(['country_code' => 'PK', 'locale_code' => 'fa-AF', 'is_default' => null]));
        $this->assertSame(3, $this->links()->count());
        $this->assertSame(1, $this->links()->where(['country_code' => 'PK', 'locale_code' => 'en'])->update(['is_default' => true]));
    }

    public function test_keys_never_change_and_the_existing_rules_still_hold(): void
    {
        $this->links()->insert(['country_code' => 'AF', 'locale_code' => 'en', 'is_default' => true]);
        $row = fn () => $this->links()->where(['country_code' => 'AF', 'locale_code' => 'en']);

        $this->reject(fn () => $row()->update(['country_code' => 'PK']));
        $this->reject(fn () => $row()->update(['locale_code' => 'fa-AF']));
        $this->reject(fn () => $row()->update(['country_code' => 'ZZ']));
        $this->assertSame(1, $row()->update(['is_default' => false]));

        // The keys and parents are as before: no duplicate link, no unknown parent, one default per country.
        $this->reject(fn () => $this->links()->insert(['country_code' => 'AF', 'locale_code' => 'en', 'is_default' => false]));
        $this->reject(fn () => $this->links()->insert(['country_code' => 'ZZ', 'locale_code' => 'en', 'is_default' => false]));
        $this->reject(fn () => $this->links()->insert(['country_code' => 'AF', 'locale_code' => 'xx', 'is_default' => false]));
        $this->links()->insert(['country_code' => 'AF', 'locale_code' => 'fa-AF', 'is_default' => true]);
        $this->reject(fn () => $row()->update(['is_default' => true]));
        $this->reject(fn () => DB::table('countries')->where('iso2', 'AF')->delete());
        $this->reject(fn () => DB::table('locales')->where('code', 'en')->delete());
        // A link can still be removed (the service does it, audited).
        $this->assertSame(1, $row()->delete());
    }

    public function test_replay_drops_and_restores_the_guards(): void
    {
        $this->links()->insert(['country_code' => 'AF', 'locale_code' => 'en', 'is_default' => false]);
        $migration = require base_path(self::PATH);
        $migration->down();
        $triggers = fn () => DB::table('sqlite_master')->where('type', 'trigger')->where('tbl_name', 'country_locales')->count();
        $this->assertSame(0, $triggers());
        $this->assertSame(1, $this->links()->update(['is_default' => 2]));

        $this->links()->update(['is_default' => 0]);
        $migration->up();
        $this->assertSame(3, $triggers());
        $this->reject(fn () => $this->links()->update(['is_default' => 2]));
        $this->assertSame(1, $this->links()->count());
    }

    public function test_the_model_casts_the_flag_and_reads_both_parents_and_the_factory_builds_links(): void
    {
        CountryLocale::factory()->state(['country_code' => 'AF', 'locale_code' => 'fa-AF'])->default()->create();
        CountryLocale::factory()->state(['country_code' => 'AF', 'locale_code' => 'en'])->create();
        $link = CountryLocale::query()->where(['country_code' => 'AF', 'locale_code' => 'fa-AF'])->firstOrFail();

        $this->assertTrue($link->is_default);
        $this->assertSame('Afghanistan', $link->country->english_name);
        $this->assertSame('Dari (Afghanistan)', $link->locale->english_name);
        $country = Country::findOrFail('AF');
        $this->assertSame([true, false], $country->locales()->orderByDesc('country_locales.is_default')->get()->map(fn ($locale) => $locale->getRelation('pivot')->is_default)->all());
        $this->assertInstanceOf(CountryLocale::class, $country->locales->first()?->getRelation('pivot'));

        $this->expectException(MassAssignmentException::class);
        CountryLocale::create(['country_code' => 'PK', 'locale_code' => 'en', 'is_default' => true]);
    }

    public function test_the_country_seeder_loads_one_default_language_per_country(): void
    {
        DB::table('country_locales')->delete();
        DB::table('countries')->whereIn('iso2', ['AF', 'PK'])->delete();
        $this->seed(CountrySeeder::class);
        $this->seed(CountrySeeder::class);

        $perCountry = DB::table('country_locales')->selectRaw('country_code, sum(is_default) as defaults, count(*) as languages')->groupBy('country_code')->get()->keyBy('country_code');
        $this->assertCount(11, $perCountry);
        $this->assertSame([], $perCountry->filter(fn ($row) => (int) $row->defaults !== 1)->keys()->all());
        $this->assertSame(3, (int) $perCountry['AF']->languages);
        $this->assertSame('fa-AF', DB::table('country_locales')->where(['country_code' => 'AF', 'is_default' => 1])->value('locale_code'));
        $this->assertSame([], DB::select('pragma foreign_key_check(country_locales)'));
    }
}
