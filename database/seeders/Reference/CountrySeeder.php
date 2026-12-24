<?php

namespace Database\Seeders\Reference;

use Database\Seeders\LocaleSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Step 1a: countries, their default language and translated names.
 * Idempotent: existing rows are never updated or removed.
 * Run with: php artisan db:seed --class="Database\Seeders\Reference\CountrySeeder"
 */
class CountrySeeder extends Seeder
{
    /** iso2 => [iso3, english, default locale, dari, pashto] */
    private const COUNTRIES = [
        'AF' => ['AFG', 'Afghanistan', 'fa-AF', 'افغانستان', 'افغانستان'],
        'PK' => ['PAK', 'Pakistan', 'en', 'پاکستان', 'پاکستان'],
        'IR' => ['IRN', 'Iran', 'fa-AF', 'ایران', 'ایران'],
        'TJ' => ['TJK', 'Tajikistan', 'en', 'تاجیکستان', 'تاجکستان'],
        'UZ' => ['UZB', 'Uzbekistan', 'en', 'ازبکستان', 'ازبکستان'],
        'TM' => ['TKM', 'Turkmenistan', 'en', 'ترکمنستان', 'ترکمنستان'],
        'IN' => ['IND', 'India', 'en', 'هند', 'هند'],
        'AE' => ['ARE', 'United Arab Emirates', 'en', 'امارات متحده عربی', 'متحده عربي امارات'],
        'TR' => ['TUR', 'Turkey', 'en', 'ترکیه', 'ترکیه'],
        'US' => ['USA', 'United States', 'en', 'ایالات متحده', 'متحده ایالتونه'],
        'GB' => ['GBR', 'United Kingdom', 'en', 'بریتانیا', 'برتانیه'],
    ];

    public function run(): void
    {
        $this->call(LocaleSeeder::class);

        DB::transaction(function (): void {
            foreach (self::COUNTRIES as $iso2 => [$iso3, $english, $default, $dari, $pashto]) {
                DB::table('countries')->insertOrIgnore([
                    'iso2' => $iso2, 'iso3' => $iso3, 'english_name' => $english, 'is_active' => true,
                ]);
                DB::table('country_locales')->insertOrIgnore(
                    ['country_code' => $iso2, 'locale_code' => $default, 'is_default' => true]
                );
                foreach (['en' => $english, 'fa-AF' => $dari, 'ps-AF' => $pashto] as $locale => $name) {
                    DB::table('country_translations')->insertOrIgnore([
                        'country_code' => $iso2, 'locale_code' => $locale, 'display_name' => $name,
                    ]);
                }
            }
            // Afghanistan is served in all three interface languages.
            foreach (['en', 'ps-AF'] as $locale) {
                DB::table('country_locales')->insertOrIgnore(
                    ['country_code' => 'AF', 'locale_code' => $locale, 'is_default' => false]
                );
            }
        });
    }
}
