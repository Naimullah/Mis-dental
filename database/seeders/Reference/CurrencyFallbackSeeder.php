<?php

namespace Database\Seeders\Reference;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CurrencyFallbackSeeder extends Seeder
{
    /** Only replace known English placeholders. Preserve customized and archived rows. */
    private const NAMES = [
        'LSL' => ['en' => 'Lesotho Loti', 'ps-AF' => 'د لیسوتو لوټي'],
        'SVC' => ['en' => 'Salvadoran Colón', 'fa-AF' => 'کولون السالوادور', 'ps-AF' => 'د السلوادور کولون'],
        'ZWG' => ['en' => 'Zimbabwean Gold', 'fa-AF' => 'طلای زیمبابوه', 'ps-AF' => 'د زیمبابوې سره زر'],
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (self::NAMES as $code => $names) {
                foreach ($names as $locale => $name) {
                    if ($locale === 'en') {
                        continue;
                    }

                    DB::table('currency_translations')
                        ->where('currency_code', $code)
                        ->where('locale_code', $locale)
                        ->where('display_name', $names['en'])
                        ->whereNull('deleted_at')
                        ->update(['display_name' => $name]);
                }
            }
        });
    }
}
