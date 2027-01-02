<?php

namespace Database\Seeders\Patients;

use App\Models\IdentityDocumentTypes\IdentityDocumentType;
use App\Models\Patients\PatientIdentityDocument;
use App\Services\Audit\AuditTrail;
use App\Services\Patients\PatientDocumentNumber;
use Illuminate\Database\QueryException;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DemoPatientIdentityDocumentSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo identity documents require a local or testing environment.');
        }
        $key = config('patient-registry.lookup_key');
        if (! is_string($key) || strlen($key) < 32) {
            $this->command?->warn('Demo identity documents skipped. Document lookup is not configured.');

            return;
        }
        $type = IdentityDocumentType::query()->where('country_code', 'AF')->where('is_active', true)
            ->whereNull('optional_format_regex')->orderBy('id')->first();
        if (! $type) {
            $this->command?->warn('No eligible Afghan document type for synthetic numbers.');

            return;
        }

        try {
            DB::transaction(function () use ($audit, $type): void {
                $clinics = DB::table('clinics')->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->pluck('id');
                foreach ($clinics as $clinic) {
                    $patient = DB::table('patients')->where('clinic_id', $clinic)->where('status', 'active')
                        ->where('first_name', 'Demo')->where('patient_no', 'PT-000001')->lockForUpdate()->value('id');
                    if (! $patient) {
                        continue;
                    }
                    $owner = ['clinic_id' => $clinic, 'patient_id' => $patient];
                    if (PatientIdentityDocument::query()->where($owner)->exists()) {
                        continue;
                    }
                    $id = PatientIdentityDocument::query()->insertGetId($owner + [
                        'document_type_id' => $type->id, 'issuing_country_code' => $type->country_code,
                        'issued_on' => now()->utc()->subYear()->toDateString(), 'created_at' => now()->utc(),
                    ] + PatientDocumentNumber::protect($clinic, $type->id, 'DEMO-ONLY-'.$patient));
                    $audit->record('patient_identity_document.created', 'patient_identity_document', $id, source: 'console', clinicId: $clinic);
                }
            });
        } catch (QueryException) {
            throw new RuntimeException('Demo patient document write failed.');
        }
    }
}
