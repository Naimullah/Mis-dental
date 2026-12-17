<?php

namespace Database\Seeders\Reference;

use Database\Seeders\LocaleSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Locale;
use ResourceBundle;
use RuntimeException;

/**
 * Master data: every ISO 3166-1 country (249), with English, Dari and Pashto names taken from
 * the CLDR data bundled with PHP's intl extension. ISO alpha-3 codes are not available there, so
 * new rows have no alpha-3 (the column is optional); rows from CountrySeeder keep theirs.
 * Idempotent: existing rows are never updated or removed.
 * Run with: php artisan db:seed --class="Database\Seeders\Reference\CountryCatalogSeeder"
 */
class CountryCatalogSeeder extends Seeder
{
    /** CLDR region codes that are not ISO 3166-1 countries. */
    private const NOT_COUNTRIES = ['AC', 'CP', 'CQ', 'DG', 'EA', 'EU', 'EZ', 'IC', 'QO', 'TA', 'UN', 'XA', 'XB', 'XK', 'ZZ'];

    /** Seeder locale => CLDR locale used for the name. */
    private const NAME_LOCALES = ['en' => 'en', 'fa-AF' => 'fa_AF', 'ps-AF' => 'ps_AF'];

    public function run(): void
    {
        if (! extension_loaded('intl')) {
            throw new RuntimeException('The PHP intl extension is required to seed the country catalog.');
        }

        $this->call(LocaleSeeder::class);

        $regions = ResourceBundle::create('en', 'ICUDATA-region')['Countries'];

        DB::transaction(function () use ($regions): void {
            foreach ($regions as $iso2 => $englishName) {
                if (preg_match('/^[A-Z]{2}$/', (string) $iso2) !== 1 || in_array($iso2, self::NOT_COUNTRIES, true)) {
                    continue;
                }

                DB::table('countries')->insertOrIgnore([
                    'iso2' => $iso2, 'iso3' => null, 'english_name' => mb_substr($englishName, 0, 120), 'is_active' => true,
                ]);

                if (! DB::table('country_locales')->where(['country_code' => $iso2, 'is_default' => true])->exists()) {
                    DB::table('country_locales')->insertOrIgnore(['country_code' => $iso2, 'locale_code' => 'en', 'is_default' => true]);
                }

                foreach (self::NAME_LOCALES as $locale => $cldr) {
                    $name = Locale::getDisplayRegion('-'.$iso2, $cldr);
                    if ($name === '' || $name === $iso2) {
                        $name = $englishName; // no translation in CLDR: fall back to English
                    }
                    DB::table('country_translations')->insertOrIgnore([
                        'country_code' => $iso2, 'locale_code' => $locale, 'display_name' => mb_substr($name, 0, 160),
                    ]);
                }
            }
        });
    }
}
