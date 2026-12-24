<?php

namespace Database\Seeders\DentalFindings;

use App\Models\DentalFindings\DentalFinding;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Opt-in demo data: four fictional findings (one withdrawn) on the demo examinations of each demo clinic's main branch
 * (patients PT-000001 to PT-000003). Notes are plainly synthetic ("Demo ..."). Local/testing only; idempotent by
 * examination, tooth and code including withdrawn rows; a signed console audit per step without any note text; the
 * whole batch rolls back if audit storage fails. The three seeded finding codes are inactive until a clinician reviews
 * them; this seeder refers to them directly, which the real screen never allows for an inactive code. Skips when the
 * demo examinations or the codes are missing, so run it after DemoExaminationSeeder and FindingCodeSeeder.
 * Run with: php artisan db:seed --class="Database\Seeders\DentalFindings\DemoDentalFindingSeeder"
 */
class DemoDentalFindingSeeder extends Seeder
{
    /** [patient no, tooth code, finding code, severity, withdrawn] */
    private const FINDINGS = [
        ['PT-000001', '16', 'CARIES', 'moderate', false],
        ['PT-000001', '46', 'RESTORATION', 'mild', true],
        ['PT-000002', '36', 'MISSING_TOOTH', 'severe', false],
        ['PT-000003', '26', 'CARIES', 'mild', false],
    ];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo dental findings may only be seeded in local or testing environments.');
        }
        if (! Schema::hasTable('dental_findings') || ! Schema::hasTable('examinations')) {
            return;
        }

        $actor = DB::table('users')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'platform_admin')->orderBy('users.id')->value('users.id');
        if ($actor === null) {
            $this->command?->warn('No platform_admin user found: demo dental findings were skipped.');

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
            $codes = DB::table('finding_codes')->pluck('code')->flip();

            foreach ($branches as $branch) {
                $clinicId = (int) $branch->clinic_id;
                $patients = DB::table('patients')->where('clinic_id', $clinicId)->pluck('id', 'patient_no');

                foreach (self::FINDINGS as $index => [$patientNo, $toothCode, $code, $severity, $withdrawn]) {
                    $examination = $patients->has($patientNo)
                        ? DB::table('examinations')->where(['clinic_id' => $clinicId, 'branch_id' => $branch->branch_id, 'patient_id' => $patients[$patientNo]])
                            ->orderBy('id')->first(['id', 'examined_at'])
                        : null;
                    if ($examination === null || ! $teeth->has($toothCode) || ! $codes->has($code)) {
                        continue;
                    }
                    $toothId = $teeth[$toothCode];
                    if (DentalFinding::where(['examination_id' => $examination->id, 'tooth_id' => $toothId, 'finding_code' => $code])->exists()) {
                        continue;
                    }

                    $finding = new DentalFinding(['severity' => $severity, 'notes' => 'Demo finding note '.($index + 1).' (fictional).']);
                    $finding->forceFill(['clinic_id' => $clinicId, 'branch_id' => $branch->branch_id, 'examination_id' => $examination->id,
                        'patient_id' => $patients[$patientNo], 'tooth_id' => $toothId, 'finding_code' => $code,
                        'recorded_at' => $examination->examined_at, 'status' => 'recorded', 'created_by' => $actor]);
                    if (! $finding->save()) {
                        throw new RuntimeException('Dental finding seed failed.');
                    }
                    $audit->record('dental_finding.created', 'dental_finding', $finding->getKey(), source: 'console', clinicId: $clinicId, scope: 'clinic');

                    if ($withdrawn) {
                        $finding->forceFill(['status' => 'withdrawn', 'withdrawn_at' => now()->format('Y-m-d H:i:s'), 'withdrawn_by' => $actor]);
                        if (! $finding->save()) {
                            throw new RuntimeException('Dental finding seed failed.');
                        }
                        $audit->record('dental_finding.withdrawn', 'dental_finding', $finding->getKey(), source: 'console', clinicId: $clinicId, scope: 'clinic');
                    }
                }
            }
        });
    }
}
