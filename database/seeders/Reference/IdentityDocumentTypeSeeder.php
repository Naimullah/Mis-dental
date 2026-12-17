<?php

namespace Database\Seeders\Reference;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Step 2b: identity document types (Afghanistan) and translations. Never required for a patient. Idempotent. */
class IdentityDocumentTypeSeeder extends Seeder
{
    /** code => [name, dari, pashto] */
    private const TYPES = [
        'TAZKIRA' => ['National ID (Tazkira)', 'تذکره', 'تذکره'],
        'PASSPORT' => ['Passport', 'پاسپورت', 'پاسپورټ'],
        'DRIVING_LICENSE' => ['Driving license', 'جواز رانندگی', 'د موټر چلولو جواز'],
    ];

    public function run(): void
    {
        $this->call(CountrySeeder::class);

        DB::transaction(function (): void {
            foreach (self::TYPES as $code => [$name, $dari, $pashto]) {
                DB::table('identity_document_types')->insertOrIgnore([
                    'country_code' => 'AF', 'code' => $code, 'name' => $name, 'is_active' => true,
                ]);
                $id = DB::table('identity_document_types')->where(['country_code' => 'AF', 'code' => $code])->value('id');
                foreach (['en' => $name, 'fa-AF' => $dari, 'ps-AF' => $pashto] as $locale => $display) {
                    DB::table('identity_document_type_translations')->insertOrIgnore([
                        'document_type_id' => $id, 'locale_code' => $locale, 'display_name' => $display,
                    ]);
                }
            }
        });
    }
}
