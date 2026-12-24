<?php

namespace Database\Seeders\Reference;

use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Table 092: the standard identity document types of Afghanistan with English, Dari and Pashto names. Never required
 * for a patient, and no format pattern is shipped (real formats are not verified). No other country gets invented types.
 *
 * Idempotent: an existing country and code is left exactly as it is (a changed name, a deactivated type or a removed
 * translation is never put back). One signed console audit entry per inserted type; the whole batch rolls back if audit
 * storage fails. Runs in local and testing only; elsewhere it does nothing and says so, so a full reference seed
 * cannot fail or write unaudited rows. Dari and Pashto names are machine-drafted and need a native reviewer.
 */
class IdentityDocumentTypeSeeder extends Seeder
{
    /** code => [name, dari, pashto] */
    private const TYPES = [
        'TAZKIRA' => ['National ID (Tazkira)', 'تذکره', 'تذکره'],
        'PASSPORT' => ['Passport', 'پاسپورت', 'پاسپورټ'],
        'DRIVING_LICENSE' => ['Driving license', 'جواز رانندگی', 'د موټر چلولو جواز'],
    ];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('Identity document types are seeded in local and testing environments only; skipped.');

            return;
        }

        $this->call(CountrySeeder::class);

        DB::transaction(function () use ($audit): void {
            foreach (self::TYPES as $code => [$name, $dari, $pashto]) {
                $id = DB::table('identity_document_types')->where(['country_code' => 'AF', 'code' => $code])->value('id');
                if ($id === null) {
                    $id = DB::table('identity_document_types')->insertGetId([
                        'country_code' => 'AF', 'code' => $code, 'name' => $name, 'is_active' => true,
                    ]);
                    $audit->record('identity_document_type.created', 'identity_document_type', $id, source: 'console');
                }

                foreach (['en' => $name, 'fa-AF' => $dari, 'ps-AF' => $pashto] as $locale => $display) {
                    $key = ['document_type_id' => $id, 'locale_code' => $locale];
                    // Includes removed translations: a rerun must not bring back a name that was removed on purpose.
                    if (DB::table('locales')->where(['code' => $locale, 'is_active' => true])->exists()
                        && ! DB::table('identity_document_type_translations')->where($key)->exists()) {
                        DB::table('identity_document_type_translations')->insert($key + ['display_name' => $display]);
                        $audit->record('identity_document_type_translation.created', 'identity_document_type_translation', "{$id}:{$locale}", source: 'console');
                    }
                }
            }
        });
    }
}
