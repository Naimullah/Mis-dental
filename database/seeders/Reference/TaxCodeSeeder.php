<?php

namespace Database\Seeders\Reference;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Step 2c: sample tax codes (Afghanistan). Rates are placeholders for development:
 * confirm them with the owner before using them for real billing. Idempotent.
 */
class TaxCodeSeeder extends Seeder
{
    /** code => [description, rate, effective_from, dari, pashto] */
    private const CODES = [
        'EXEMPT' => ['No tax', '0', '2020-01-01', 'معاف از مالیات', 'له مالیې معاف'],
        'BRT' => ['Business receipts tax', '2', '2020-01-01', 'مالیه عواید تجارتی', 'د سوداګریزو عوایدو مالیه'],
    ];

    public function run(): void
    {
        $this->call(CountrySeeder::class);

        DB::transaction(function (): void {
            foreach (self::CODES as $code => [$description, $rate, $from, $dari, $pashto]) {
                DB::table('tax_codes')->insertOrIgnore([
                    'country_code' => 'AF', 'code' => $code, 'description' => $description,
                    'rate_percent' => $rate, 'effective_from' => $from, 'effective_to' => null,
                ]);
                $id = DB::table('tax_codes')->where(['country_code' => 'AF', 'code' => $code, 'effective_from' => $from])->value('id');
                foreach (['en' => $description, 'fa-AF' => $dari, 'ps-AF' => $pashto] as $locale => $display) {
                    DB::table('tax_code_translations')->insertOrIgnore([
                        'tax_code_id' => $id, 'locale_code' => $locale, 'display_name' => $display,
                    ]);
                }
            }
        });
    }
}
