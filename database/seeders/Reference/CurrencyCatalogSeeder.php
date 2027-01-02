<?php

namespace Database\Seeders\Reference;

use Database\Seeders\LocaleSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use App\Support\IsoCurrency;
use ResourceBundle;
use RuntimeException;

/**
 * Master data: the active ISO 4217 currencies, with symbol, minor units and English, Dari and
 * Pashto names from the CLDR data bundled with PHP's intl extension.
 * Preserve existing data except known English placeholders in localized rows.
 * Run with: php artisan db:seed --class="Database\Seeders\Reference\CurrencyCatalogSeeder"
 */
class CurrencyCatalogSeeder extends Seeder
{
    public function run(): void
    {
        if (! extension_loaded('intl')) {
            throw new RuntimeException('The PHP intl extension is required to seed the currency catalog.');
        }

        $this->call(LocaleSeeder::class);

        $en = ResourceBundle::create('en', 'ICUDATA-curr')['Currencies'];
        $fa = ResourceBundle::create('fa', 'ICUDATA-curr')['Currencies'];
        $ps = ResourceBundle::create('ps', 'ICUDATA-curr')['Currencies'];

        DB::transaction(function () use ($en, $fa, $ps): void {
            foreach (IsoCurrency::units() as $code => $minor) {
                if (in_array($code, ['BOV', 'CHE', 'CHW', 'CLF', 'COU', 'MXV', 'USN', 'UYI', 'UYW', 'XAD'], true)) {
                    continue;
                }
                $entry = $en[$code] ?? null;
                if ($entry === null) {
                    continue;
                }
                $english = (string) $entry[1];
                $symbol = (string) $entry[0];


                DB::table('currencies')->insertOrIgnore([
                    'code' => $code, 'english_name' => mb_substr($english, 0, 100),
                    'symbol' => mb_substr($symbol, 0, 12), 'minor_units' => (int) $minor, 'is_active' => true,
                ]);

                foreach (['en' => $english, 'fa-AF' => $fa[$code][1] ?? $english, 'ps-AF' => $ps[$code][1] ?? $english] as $locale => $name) {
                    DB::table('currency_translations')->insertOrIgnore([
                        'currency_code' => $code, 'locale_code' => $locale, 'display_name' => mb_substr((string) $name, 0, 120),
                    ]);
                }
            }
            $this->call(CurrencyFallbackSeeder::class);
        });
    }
}
