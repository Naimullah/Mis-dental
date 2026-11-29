<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ToothNumberingSystemTranslationSeeder extends Seeder
{
    private const NAMES = [
        'fa-AF' => ['fdi' => 'اف‌دی‌آی (ISO 3950)', 'universal' => 'یونیورسال (ADA)', 'palmer' => 'پالمر'],
        'ps-AF' => ['fdi' => 'اېف‌ډي‌آی (ISO 3950)', 'universal' => 'یونیورسل (ADA)', 'palmer' => 'پالمر'],
    ];

    public function run(?string $locale = null): void
    {
        $codes = $locale === null ? array_keys(self::NAMES) : array_intersect([$locale], array_keys(self::NAMES));
        $languages = DB::table('locales')->whereIn('code', $codes)->pluck('code');
        $systems = DB::table('tooth_numbering_systems')->pluck('code');
        $rows = [];

        foreach ($languages as $code) {
            foreach ($systems as $system) {
                if (isset(self::NAMES[$code][$system])) {
                    $rows[] = ['numbering_system_code' => $system, 'locale_code' => $code, 'display_name' => self::NAMES[$code][$system]];
                }
            }
        }

        if ($rows !== []) {
            DB::table('tooth_numbering_system_translations')->insertOrIgnore($rows);
        }
    }
}
