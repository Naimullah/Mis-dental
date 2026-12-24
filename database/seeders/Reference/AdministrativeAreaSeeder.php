<?php

namespace Database\Seeders\Reference;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Step 2d: the 34 provinces of Afghanistan with English and Dari names. Idempotent. */
class AdministrativeAreaSeeder extends Seeder
{
    /** area_code => [english, dari] */
    private const PROVINCES = [
        'BDS' => ['Badakhshan', 'بدخشان'], 'BDG' => ['Badghis', 'بادغیس'], 'BGL' => ['Baghlan', 'بغلان'],
        'BAL' => ['Balkh', 'بلخ'], 'BAM' => ['Bamyan', 'بامیان'], 'DAY' => ['Daykundi', 'دایکندی'],
        'FRA' => ['Farah', 'فراه'], 'FYB' => ['Faryab', 'فاریاب'], 'GHA' => ['Ghazni', 'غزنی'],
        'GHO' => ['Ghor', 'غور'], 'HEL' => ['Helmand', 'هلمند'], 'HER' => ['Herat', 'هرات'],
        'JOW' => ['Jowzjan', 'جوزجان'], 'KAB' => ['Kabul', 'کابل'], 'KAN' => ['Kandahar', 'کندهار'],
        'KAP' => ['Kapisa', 'کاپیسا'], 'KHO' => ['Khost', 'خوست'], 'KNR' => ['Kunar', 'کنر'],
        'KDZ' => ['Kunduz', 'کندز'], 'LAG' => ['Laghman', 'لغمان'], 'LOG' => ['Logar', 'لوگر'],
        'NAN' => ['Nangarhar', 'ننگرهار'], 'NIM' => ['Nimruz', 'نیمروز'], 'NUR' => ['Nuristan', 'نورستان'],
        'PIA' => ['Paktia', 'پکتیا'], 'PKA' => ['Paktika', 'پکتیکا'], 'PAN' => ['Panjshir', 'پنجشیر'],
        'PAR' => ['Parwan', 'پروان'], 'SAM' => ['Samangan', 'سمنگان'], 'SAR' => ['Sar-e Pol', 'سرپل'],
        'TAK' => ['Takhar', 'تخار'], 'URU' => ['Urozgan', 'ارزگان'], 'WAR' => ['Wardak', 'وردک'],
        'ZAB' => ['Zabul', 'زابل'],
    ];

    public function run(): void
    {
        $this->call(CountrySeeder::class);

        DB::transaction(function (): void {
            foreach (self::PROVINCES as $code => [$english, $dari]) {
                $id = DB::table('administrative_areas')->where('country_code', 'AF')
                    ->whereRaw('upper(area_code) = ?', [$code])->value('id');
                if ($id === null) {
                    $id = DB::table('administrative_areas')->insertGetId([
                        'country_code' => 'AF', 'parent_id' => null, 'level_code' => 'province',
                        'area_code' => $code, 'canonical_name' => $english, 'is_active' => true,
                    ]);
                }
                foreach (['en' => $english, 'fa-AF' => $dari] as $locale => $display) {
                    $key = ['area_id' => $id, 'locale_code' => $locale];
                    // Reruns must leave edited and explicitly removed names alone.
                    if (! DB::table('administrative_area_translations')->where($key)->exists()) {
                        DB::table('administrative_area_translations')->insert($key + ['display_name' => $display]);
                    }
                }
            }
        });
    }
}
