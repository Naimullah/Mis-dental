<?php

namespace Database\Seeders\Reference;

use Illuminate\Database\Seeder;
use Database\Seeders\LocaleSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Step 1b: currencies and translated names.
 * Idempotent: existing rows are never updated or removed.
 * Run with: php artisan db:seed --class="Database\Seeders\Reference\CurrencySeeder"
 */
class CurrencySeeder extends Seeder
{
    /** code => [english, symbol, minor units, dari, pashto] */
    private const CURRENCIES = [
        'AFN' => ['Afghan Afghani', '؋', 2, 'افغانی', 'افغانۍ'],
        'USD' => ['US Dollar', '$', 2, 'دالر امریکایی', 'امریکايي ډالر'],
        'EUR' => ['Euro', '€', 2, 'یورو', 'یورو'],
        'GBP' => ['Pound Sterling', '£', 2, 'پوند استرلینگ', 'پاونډ سټرلینګ'],
        'PKR' => ['Pakistani Rupee', '₨', 2, 'روپیه پاکستانی', 'پاکستاني روپۍ'],
        'IRR' => ['Iranian Rial', '﷼', 2, 'ریال ایران', 'ایراني ریال'],
        'INR' => ['Indian Rupee', '₹', 2, 'روپیه هندی', 'هندي روپۍ'],
        'AED' => ['UAE Dirham', 'د.إ', 2, 'درهم امارات', 'د امارات درهم'],
    ];

    public function run(): void
    {
        $this->call(LocaleSeeder::class);

        DB::transaction(function (): void {
            foreach (self::CURRENCIES as $code => [$english, $symbol, $minor, $dari, $pashto]) {
                DB::table('currencies')->insertOrIgnore([
                    'code' => $code, 'english_name' => $english, 'symbol' => $symbol,
                    'minor_units' => $minor, 'is_active' => true,
                ]);
                foreach (['en' => $english, 'fa-AF' => $dari, 'ps-AF' => $pashto] as $locale => $name) {
                    DB::table('currency_translations')->insertOrIgnore([
                        'currency_code' => $code, 'locale_code' => $locale, 'display_name' => $name,
                    ]);
                }
            }
        });
    }
}
