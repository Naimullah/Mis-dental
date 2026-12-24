<?php

namespace Database\Seeders\Diagnoses;

use App\Models\Diagnoses\Diagnosis;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Opt-in demo data: four fictional diagnoses (provisional, confirmed, resolved, entered in error) at the main branch of
 * each demo clinic, for the demo dentist and the demo patients PT-000001 to PT-000003, linked to the patient's demo
 * examination when there is one. The text is plainly synthetic ("Demo ..."). Local/testing only; idempotent by patient,
 * tooth and code including every state; each step also writes its state-history event; a signed console audit per step
 * without any code or text; the whole batch rolls back if audit storage fails. The demo user stands in for the dentist
 * as actor; the service (not this seeder) enforces that only the diagnosing dentist acts. The seeded diagnosis codes are
 * inactive until a clinician reviews them; this seeder refers to them directly, which the real screen never allows for
 * an inactive code. Skips when the codes or demo data are missing; run it after DemoExaminationSeeder and
 * DiagnosisCodeSeeder.
 * Run with: php artisan db:seed --class="Database\Seeders\Diagnoses\DemoDiagnosisSeeder"
 */
class DemoDiagnosisSeeder extends Seeder
{
    /** [patient no, tooth code, diagnosis code, later states in order] */
    private const DIAGNOSES = [
        ['PT-000001', '16', 'DENTAL_CARIES', ['confirmed', 'resolved']],
        ['PT-000001', '46', 'PULPITIS', ['confirmed']],
        ['PT-000002', null, 'GINGIVITIS', []],
        ['PT-000003', '26', 'DENTAL_CARIES', ['entered_in_error']],
    ];

    private const EVENT = ['confirmed' => 'confirmed', 'resolved' => 'resolved', 'entered_in_error' => 'voided'];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo diagnoses may only be seeded in local or testing environments.');
        }
        if (! Schema::hasTable('diagnoses') || ! Schema::hasTable('examinations')) {
            return;
        }

        $actor = DB::table('users')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'platform_admin')->orderBy('users.id')->value('users.id');
        if ($actor === null) {
            $this->command?->warn('No platform_admin user found: demo diagnoses were skipped.');

            return;
        }

        DB::transaction(function () use ($audit, $actor): void {
            $branches = DB::table('clinic_branches')
                ->join('clinics', 'clinics.id', '=', 'clinic_branches.clinic_id')
                ->whereIn('clinics.code', ['DEMO-KABUL', 'DEMO-HERAT'])
                ->where('clinic_branches.is_main_branch', 1)->where('clinic_branches.status', '!=', 'closed')
                ->orderBy('clinic_branches.id')
                ->get(['clinic_branches.id as branch_id', 'clinic_branches.clinic_id']);
            $teeth = DB::table('teeth')->pluck('id', 'tooth_code');
            $codes = DB::table('diagnosis_codes')->pluck('code')->flip();

            foreach ($branches as $branch) {
                $clinicId = (int) $branch->clinic_id;
                $dentist = DB::table('dentists')->where('clinic_id', $clinicId)
                    ->where('professional_registration_no', 'DEMO-DENT-'.$clinicId)->where('professional_status', 'active')->value('id');
                $patients = DB::table('patients')->where('clinic_id', $clinicId)->pluck('id', 'patient_no');
                if ($dentist === null) {
                    continue;
                }

                foreach (self::DIAGNOSES as $index => [$patientNo, $toothCode, $code, $path]) {
                    if (! $patients->has($patientNo) || ! $codes->has($code) || ($toothCode !== null && ! $teeth->has($toothCode))) {
                        continue;
                    }
                    $toothId = $toothCode === null ? null : $teeth[$toothCode];
                    if (Diagnosis::where(['clinic_id' => $clinicId, 'patient_id' => $patients[$patientNo], 'diagnosis_code' => $code])
                        ->where(fn ($q) => $toothId === null ? $q->whereNull('tooth_id') : $q->where('tooth_id', $toothId))->exists()) {
                        continue;
                    }
                    $examination = DB::table('examinations')->where(['clinic_id' => $clinicId, 'branch_id' => $branch->branch_id,
                        'patient_id' => $patients[$patientNo]])->orderBy('id')->value('id');

                    $diagnosis = new Diagnosis(['dentist_id' => $dentist, 'examination_id' => $examination, 'tooth_id' => $toothId,
                        'diagnosis_code' => $code, 'diagnosis_text' => 'Demo diagnosis '.($index + 1).' (fictional).']);
                    $diagnosis->forceFill(['clinic_id' => $clinicId, 'branch_id' => $branch->branch_id, 'patient_id' => $patients[$patientNo],
                        'status' => 'provisional', 'created_by' => $actor]);
                    if (! $diagnosis->save()) {
                        throw new RuntimeException('Diagnosis seed failed.');
                    }
                    $this->event($diagnosis, null, 'provisional', $actor);
                    $audit->record('diagnosis.created', 'diagnosis', $diagnosis->getKey(), source: 'console', clinicId: $clinicId, scope: 'clinic');

                    $from = 'provisional';
                    foreach ($path as $to) {
                        $diagnosis->forceFill(['status' => $to]);
                        if (! $diagnosis->save()) {
                            throw new RuntimeException('Diagnosis seed failed.');
                        }
                        $this->event($diagnosis, $from, $to, $actor);
                        $audit->record('diagnosis.'.self::EVENT[$to], 'diagnosis', $diagnosis->getKey(), source: 'console', clinicId: $clinicId, scope: 'clinic');
                        $from = $to;
                    }
                }
            }
        });
    }

    private function event(Diagnosis $diagnosis, ?string $from, string $to, int $actor): void
    {
        DB::table('diagnosis_events')->insert(['clinic_id' => $diagnosis->clinic_id, 'diagnosis_id' => $diagnosis->getKey(),
            'from_status' => $from, 'to_status' => $to, 'actor_id' => $actor, 'occurred_at' => now()->format('Y-m-d H:i:s')]);
    }
}
