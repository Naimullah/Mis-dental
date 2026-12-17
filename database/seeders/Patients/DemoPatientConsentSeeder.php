<?php

namespace Database\Seeders\Patients;

use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\Patients\PatientConsent;
use App\Services\Audit\AuditTrail;
use Database\Seeders\ConsentTemplates\ConsentTemplateVersionSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Opt-in synthetic history only. Never creates a signature or evidence object. */
class DemoPatientConsentSeeder extends Seeder
{
    private const EXAMPLES = [
        'GENERAL_TREATMENT' => ['status' => 'draft', 'guardian' => false],
        'TOOTH_EXTRACTION' => ['status' => 'given', 'guardian' => false],
        'ROOT_CANAL' => ['status' => 'withdrawn', 'guardian' => false],
        'ORTHODONTIC_TREATMENT' => ['status' => 'given', 'guardian' => true],
        'DENTAL_RADIOGRAPHY' => ['status' => 'draft', 'guardian' => true],
    ];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo patient consents require local or testing mode.');
        }

        DB::transaction(function () use ($audit): void {
            $clinicId = DB::table('clinics')->where('code', 'DEMO-KABUL')->sole()->id;
            $actor = DB::table('users')->join('user_branch_memberships as m', 'm.user_id', '=', 'users.id')
                ->where(['m.clinic_id' => $clinicId, 'm.status' => 'active', 'users.scope' => 'clinic',
                    'users.email' => 'kabul.dentist@example.test', 'users.is_active' => true])
                ->where('m.starts_at', '<=', now()->utc())
                ->where(fn ($query) => $query->whereNull('m.ends_at')->orWhere('m.ends_at', '>', now()->utc()))
                ->distinct()->sole(['users.id'])->id;
            foreach (self::EXAMPLES as $code => $example) {
                $guardian = $example['guardian'];
                $status = $example['status'];
                $name = $guardian ? 'Patient Two' : 'Patient One';
                $patient = DB::table('patients')->where([
                    'clinic_id' => $clinicId, 'status' => 'active', 'first_name' => 'Demo', 'last_name' => $name,
                    'patient_no' => $guardian ? 'PT-000002' : 'PT-000001',
                ])->sole(['id']);
                $version = $this->placeholder($clinicId, $code);
                if (PatientConsent::forClinic($clinicId)->where('patient_id', $patient->id)
                    ->where('template_version_id', $version->id)->exists()) {
                    continue;
                }

                $row = PatientConsent::query()->forceCreate([
                    'clinic_id' => $clinicId, 'patient_id' => $patient->id, 'template_version_id' => $version->id,
                    'captured_by' => $actor, 'consent_status' => $status, 'lawful_basis' => 'consent',
                    'given_at' => $status === 'draft' ? null : '2026-01-02 09:00:00',
                    'withdrawn_at' => $status === 'withdrawn' ? '2026-01-03 09:00:00' : null,
                    'signer_name' => $guardian ? 'Demo Guardian' : 'Demo '.$name,
                    'signer_relationship' => $guardian ? 'guardian' : 'self', 'is_guardian' => $guardian,
                ]);
                $audit->record('patient_consent.created', 'patient_consent', $row->getKey(),
                    source: 'console', clinicId: $clinicId, scope: 'clinic');
            }
        });
    }

    private function placeholder(int $clinicId, string $code): ConsentTemplateVersion
    {
        $versionCode = ConsentTemplateVersionSeeder::VERSION;
        $version = ConsentTemplateVersion::forClinic($clinicId)
            ->whereHas('template', fn ($query) => $query->where('clinic_id', $clinicId)
                ->where('consent_code', $code)->whereNull('deleted_at'))
            ->where(['locale_code' => 'en', 'version_code' => $versionCode])
            ->where('effective_from', '<=', '2026-01-02')
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', '2026-01-02'))
            ->sole();
        $key = ConsentTemplateVersion::storageKey($clinicId, $version->template_id, 'en', $versionCode);
        $text = "SYNTHETIC PLACEHOLDER - NOT LEGAL WORDING\n{$code} / en / {$versionCode}\n";
        if ($key !== $version->content_storage_key || ! hash_equals($version->text_hash, hash('sha256', $text))
            || Storage::disk('local')->get($key) !== $text) {
            throw new RuntimeException('Demo consents require verified synthetic template wording.');
        }

        return $version;
    }
}
