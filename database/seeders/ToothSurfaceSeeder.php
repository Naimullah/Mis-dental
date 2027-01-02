<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class ToothSurfaceSeeder extends Seeder
{
    public function run(): void
    {
        $labels = [
            'M' => ['Mesial', 'مزیال', 'مېزیال'],
            'D' => ['Distal', 'دیستال', 'ډیسټال'],
            'B' => ['Buccal', 'سمت گونه', 'د اننګي خوا'],
            'L' => ['Lingual', 'سمت زبان', 'د ژبې خوا'],
            'O' => ['Occlusal', 'سطح جونده', 'د ژولو سطحه'],
            'I' => ['Incisal', 'لبهٔ بُرنده', 'پرېکوونکې څنډه'],
            'P' => ['Palatal', 'سمت کام', 'د تالو خوا'],
            'F' => ['Facial', 'سمت صورت', 'د مخ خوا'],
        ];
        DB::transaction(function () use ($labels): void {
            $locales = DB::table('locales')->where('is_active', true)->pluck('code');
            foreach ($labels as $code => $names) {
                $id = DB::table('tooth_surfaces')->where('code', $code)->value('id')
                    ?? DB::table('tooth_surfaces')->insertGetId(['code' => $code, 'name' => $names[0]]);
                foreach (['en', 'fa-AF', 'ps-AF'] as $index => $locale) {
                    if ($locales->contains($locale)) {
                        DB::table('tooth_surface_translations')->insertOrIgnore([
                            'surface_id' => $id, 'locale_code' => $locale, 'display_name' => $names[$index],
                        ]);
                    }
                }
            }
        });
    }
}
