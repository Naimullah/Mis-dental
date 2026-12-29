<?php

namespace Database\Seeders\Laboratory;

use App\Services\Audit\AuditTrail;
use App\Services\Laboratory\LaboratoryServiceTranslations;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Opt-in demo data: Dari and Pashto names for the demo service. Never overwrite or restore. Local and test only. */
final class LaboratoryServiceTranslationSeeder extends Seeder
{
    private const NAMES = [
        'fa-AF' => 'تاج آزمایشی (قیمت واقعی نیست)',
        'ps-AF' => 'ازمایښتي تاج (اصلي بیه نه ده)',
    ];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        DB::transaction(function () use ($audit): void {
            foreach (DB::table('laboratory_service_catalog')->where('code', 'DEMO-CROWN')->whereNull('deleted_at')->get(['id', 'clinic_id']) as $service) {
                $enabled = LaboratoryServiceTranslations::languages((int) $service->clinic_id)->pluck('locales.code');
                foreach (self::NAMES as $locale => $name) {
                    $key = ['clinic_id' => $service->clinic_id, 'lab_service_id' => $service->id, 'locale_code' => $locale];
                    if (! $enabled->contains($locale) || DB::table('laboratory_service_translations')->where($key)->exists()) {
                        continue;
                    }
                    DB::table('laboratory_service_translations')->insert([...$key, 'display_name' => $name]);
                    $log = $audit->record('clinic.laboratory_service_translation_created', 'laboratory_service_translation',
                        $service->id.':'.$locale, source: 'console', clinicId: (int) $service->clinic_id, scope: 'clinic');
                    $audit->recordChanges($log, ['display_name' => [null, $name]]);
                }
            }
        });
    }
}
