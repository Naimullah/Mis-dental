<?php

namespace Database\Seeders\Services;

use Illuminate\Database\Seeder;
use Database\Seeders\LocaleSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Step 3: platform service catalog (categories, services and their translations).
 * Idempotent: existing rows are never updated or removed.
 * Run with: php artisan db:seed --class="Database\Seeders\Services\ServiceCatalogSeeder"
 */
class ServiceCatalogSeeder extends Seeder
{
    /** code => [english, dari, pashto, parent code|null] */
    private const CATEGORIES = [
        'DIAGNOSTIC' => ['Diagnostic', 'تشخیصی', 'تشخیصي', null],
        'PREVENTIVE' => ['Preventive', 'پیشگیری', 'مخنیوی', null],
        'RESTORATIVE' => ['Restorative', 'ترمیمی', 'ترمیمي', null],
        'ENDODONTIC' => ['Endodontics', 'درمان ریشه', 'د ریښې درملنه', null],
        'SURGERY' => ['Oral surgery', 'جراحی دهان', 'د خولې جراحي', null],
        'PROSTHETIC' => ['Prosthodontics', 'پروتز', 'پروتیز', null],
        'ORTHODONTIC' => ['Orthodontics', 'ارتودانتیکس', 'اورتودانټیکس', null],
        'FILLING' => ['Fillings', 'پرکاری', 'ډکول', 'RESTORATIVE'],
    ];

    /** code => [category, english, dari, pashto, minutes] */
    private const SERVICES = [
        'EXAM' => ['DIAGNOSTIC', 'Dental examination', 'معاینه دندان', 'د غاښونو معاینه', 20],
        'XRAY' => ['DIAGNOSTIC', 'Dental X-ray', 'رادیوگرافی دندان', 'د غاښ ایکس رې', 10],
        'CLEANING' => ['PREVENTIVE', 'Scaling and cleaning', 'جرم گیری', 'د غاښونو پاکول', 40],
        'FLUORIDE' => ['PREVENTIVE', 'Fluoride treatment', 'درمان فلوراید', 'د فلورایډ درملنه', 20],
        'FILL_COMP' => ['FILLING', 'Composite filling', 'پرکاری کامپوزیت', 'کامپوزیټ ډکول', 45],
        'FILL_AMAL' => ['FILLING', 'Amalgam filling', 'پرکاری املگم', 'املګم ډکول', 40],
        'ROOT_CANAL' => ['ENDODONTIC', 'Root canal treatment', 'درمان ریشه', 'د ریښې درملنه', 90],
        'EXTRACT' => ['SURGERY', 'Tooth extraction', 'کشیدن دندان', 'د غاښ ایستل', 30],
        'WISDOM' => ['SURGERY', 'Wisdom tooth removal', 'کشیدن دندان عقل', 'د عقل غاښ ایستل', 60],
        'CROWN' => ['PROSTHETIC', 'Dental crown', 'روکش دندان', 'د غاښ تاج', 60],
        'DENTURE' => ['PROSTHETIC', 'Complete denture', 'دندان مصنوعی کامل', 'بشپړ مصنوعي غاښ', 60],
        'BRACES' => ['ORTHODONTIC', 'Braces consultation', 'مشاوره ارتودانتیکس', 'د اورتودانټیکس مشوره', 30],
    ];

    public function run(): void
    {
        $this->call(LocaleSeeder::class);

        DB::transaction(function (): void {
            $ids = [];
            // Parents first, so a child can reference its parent's id.
            foreach (self::CATEGORIES as $code => [$english, $dari, $pashto, $parent]) {
                $existing = $this->categoryId($code);
                if ($existing === null) {
                    DB::table('service_categories')->insert([
                        'code' => $code, 'name' => $english,
                        'parent_id' => $parent === null ? null : $ids[$parent], 'is_active' => true,
                    ]);
                }
                $ids[$code] = $this->categoryId($code);
                foreach (['en' => $english, 'fa-AF' => $dari, 'ps-AF' => $pashto] as $locale => $name) {
                    DB::table('service_category_translations')->insertOrIgnore([
                        'category_id' => $ids[$code], 'locale_code' => $locale, 'display_name' => $name,
                    ]);
                }
            }

            foreach (self::SERVICES as $code => [$category, $english, $dari, $pashto, $minutes]) {
                $id = DB::table('services')->whereRaw('lower(code) = ?', [strtolower($code)])->value('id');
                if ($id === null) {
                    $id = DB::table('services')->insertGetId([
                        'category_id' => $ids[$category], 'code' => $code, 'name' => $english,
                        'default_duration_minutes' => $minutes, 'is_active' => true,
                    ]);
                }
                foreach (['en' => $english, 'fa-AF' => $dari, 'ps-AF' => $pashto] as $locale => $name) {
                    DB::table('service_translations')->insertOrIgnore([
                        'service_id' => $id, 'locale_code' => $locale, 'display_name' => $name,
                    ]);
                }
            }
        });
    }

    private function categoryId(string $code): ?int
    {
        $id = DB::table('service_categories')->whereRaw('lower(code) = ?', [strtolower($code)])->value('id');

        return $id === null ? null : (int) $id;
    }
}
