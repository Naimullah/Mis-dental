<?php

namespace Database\Seeders\Reference;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Step 2a: license types (Afghanistan) and translations. Idempotent. */
class LicenseTypeSeeder extends Seeder
{
    /** code => [name, applies_to, dari, pashto] */
    private const TYPES = [
        'DENTAL_PRACTICE' => ['Dental practitioner license', 'practitioner', 'جواز فعالیت دندانپزشک', 'د غاښ ډاکټر جواز'],
        'CLINIC_OPERATION' => ['Clinic operating license', 'facility', 'جواز فعالیت کلینیک', 'د کلینیک د فعالیت جواز'],
        'BUSINESS_REG' => ['Business registration', 'legal_entity', 'ثبت تجارتی', 'سوداګریز ثبت'],
    ];

    public function run(): void
    {
        $this->call(CountrySeeder::class);

        DB::transaction(function (): void {
            foreach (self::TYPES as $code => [$name, $applies, $dari, $pashto]) {
                DB::table('license_types')->insertOrIgnore([
                    'country_code' => 'AF', 'code' => $code, 'name' => $name, 'applies_to' => $applies, 'is_active' => true,
                ]);
                $id = DB::table('license_types')->where(['country_code' => 'AF', 'code' => $code])->value('id');
                foreach (['en' => $name, 'fa-AF' => $dari, 'ps-AF' => $pashto] as $locale => $display) {
                    DB::table('license_type_translations')->insertOrIgnore([
                        'license_type_id' => $id, 'locale_code' => $locale, 'display_name' => $display,
                    ]);
                }
            }
        });
    }
}
