<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ToothTranslationSeeder extends Seeder
{
    // Snapshot of the original tooth labels, in FDI quadrant and position order.
    private const LABELS = [
        'fa-AF' => [
            ':position :side',
            ['بالا راست', 'بالا چپ', 'پایین چپ', 'پایین راست'],
            ['دندان پیشین مرکزی', 'دندان پیشین جانبی', 'دندان نیش', 'دندان آسیای کوچک اول', 'دندان آسیای کوچک دوم', 'دندان آسیای بزرگ اول', 'دندان آسیای بزرگ دوم', 'دندان آسیای بزرگ سوم'],
        ],
        'ps-AF' => [
            ':side :position',
            ['پورته ښی', 'پورته کیڼ', 'ښکته کیڼ', 'ښکته ښی'],
            ['منځنی پرېکوونکی غاښ', 'اړخیز پرېکوونکی غاښ', 'نیش غاښ', 'لومړی کوچنی ژرنده غاښ', 'دویم کوچنی ژرنده غاښ', 'لومړی لوی ژرنده غاښ', 'دویم لوی ژرنده غاښ', 'درېیم لوی ژرنده غاښ'],
        ],
    ];

    public function run(?string $locale = null): void
    {
        $languages = DB::table('locales')->whereIn('code', $locale === null ? array_keys(self::LABELS) : array_intersect([$locale], array_keys(self::LABELS)))->pluck('code');
        $teeth = DB::table('teeth')->get(['id', 'tooth_code', 'dentition_type']);
        $rows = [];

        foreach ($languages as $code) {
            [$template, $sides, $positions] = self::LABELS[$code];
            foreach ($teeth as $tooth) {
                $position = (int) $tooth->tooth_code[1] - 1;
                if ($tooth->dentition_type === 'primary' && $position >= 3) {
                    $position += 2;
                }

                $rows[] = [
                    'tooth_id' => $tooth->id,
                    'locale_code' => $code,
                    'display_name' => strtr($template, [
                        ':position' => $positions[$position],
                        ':side' => $sides[((int) $tooth->tooth_code[0] - 1) % 4],
                    ]),
                ];
            }
        }

        if ($rows !== []) {
            DB::table('tooth_translations')->insertOrIgnore($rows);
        }
    }
}
