<?php

namespace Database\Seeders\ConsentTemplates;

use App\Models\Clinics\Clinic;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ConsentTemplateSeeder extends Seeder
{
    private const DRAFTS = [
        'GENERAL_TREATMENT' => 'GENERAL',
        'TOOTH_EXTRACTION' => 'SURGICAL',
        'ROOT_CANAL' => 'ENDODONTIC',
        'DENTAL_IMPLANT' => 'IMPLANT',
        'ORTHODONTIC_TREATMENT' => 'ORTHODONTIC',
        'LOCAL_ANESTHESIA' => 'ANESTHESIA',
        'DENTAL_RADIOGRAPHY' => 'RADIOGRAPHY',
        'CLINICAL_PHOTOGRAPHY' => 'PHOTOGRAPHY',
    ];

    public function run(AuditTrail $audit, int $clinicId): void
    {
        DB::transaction(function () use ($audit, $clinicId): void {
            $clinic = Clinic::query()->lockForUpdate()->findOrFail($clinicId);
            foreach (self::DRAFTS as $code => $type) {
                if (ConsentTemplate::forClinic($clinicId)->withTrashed()->where('consent_code', $code)->exists()) {
                    continue;
                }

                $template = new ConsentTemplate(['consent_code' => $code, 'consent_type' => $type]);
                $template->clinic()->associate($clinic);
                if (! $template->save()) {
                    throw new \RuntimeException('Consent template seed failed.');
                }
                $audit->record('consent_template.created', 'consent_template', $template->getKey(),
                    source: 'console', clinicId: $clinicId, scope: 'clinic');
            }
        });
    }
}
