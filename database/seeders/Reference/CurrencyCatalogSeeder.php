<?php

namespace Database\Seeders\Reference;

use Database\Seeders\LocaleSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use NumberFormatter;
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
    /** Active ISO 4217 alphabetic codes (funds and precious metals excluded). */
    private const CODES = 'AED AFN ALL AMD ANG AOA ARS AUD AWG AZN BAM BBD BDT BGN BHD BIF BMD BND BOB BRL BSD BTN BWP BYN BZD CAD CDF CHF CLP CNY COP CRC CUP CVE CZK DJF DKK DOP DZD EGP ERN ETB EUR FJD FKP GBP GEL GHS GIP GMD GNF GTQ GYD HKD HNL HTG HUF IDR ILS INR IQD IRR ISK JMD JOD JPY KES KGS KHR KMF KPW KRW KWD KYD KZT LAK LBP LKR LRD LSL LYD MAD MDL MGA MKD MMK MNT MOP MRU MUR MVR MWK MXN MYR MZN NAD NGN NIO NOK NPR NZD OMR PAB PEN PGK PHP PKR PLN PYG QAR RON RSD RUB RWF SAR SBD SCR SDG SEK SGD SHP SLE SOS SRD SSP STN SVC SYP SZL THB TJS TMT TND TOP TRY TTD TWD TZS UAH UGX USD UYU UZS VES VND VUV WST XAF XCD XOF XPF YER ZAR ZMW ZWG';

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
            foreach (explode(' ', self::CODES) as $code) {
                $entry = $en[$code] ?? null;
                if ($entry === null) {
                    continue;
                }
                $english = (string) $entry[1];
                $symbol = (string) $entry[0];
                $minor = (new NumberFormatter('en@currency='.$code, NumberFormatter::CURRENCY))
                    ->getAttribute(NumberFormatter::FRACTION_DIGITS);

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
