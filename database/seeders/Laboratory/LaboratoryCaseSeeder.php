<?php

namespace Database\Seeders\Laboratory;

use App\Models\Laboratory\DentalLaboratory;
use App\Models\Laboratory\LaboratoryCase;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Opt-in demo data: one made-up ordered case for each demo laboratory, for a demo patient and dentist of the clinic.
 * Local and test only; a clinic without a patient and an assigned dentist is skipped.
 */
final class LaboratoryCaseSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        DB::transaction(function () use ($audit): void {
            foreach (DentalLaboratory::where(['code' => 'DEMO-LAB', 'status' => 'active'])->get() as $laboratory) {
                $clinicId = $laboratory->clinic_id;
                if (LaboratoryCase::where(['clinic_id' => $clinicId, 'case_no' => 'DEMO-CASE'])->exists()) {
                    continue;
                }
                $assignment = DB::table('dentist_branch_assignments as a')
                    ->join('dentists as d', fn ($join) => $join->on('d.clinic_id', '=', 'a.clinic_id')->on('d.id', '=', 'a.dentist_id'))
                    ->join('patients as p', fn ($join) => $join->on('p.clinic_id', '=', 'a.clinic_id')->on('p.registered_at_branch_id', '=', 'a.branch_id'))
                    ->where(['a.clinic_id' => $clinicId, 'a.status' => 'active', 'd.professional_status' => 'active', 'p.status' => 'active'])
                    ->orderBy('a.branch_id')->orderBy('p.id')->orderBy('d.id')
                    ->first(['a.branch_id', 'a.dentist_id', 'p.id as patient_id']);
                if ($assignment === null) {
                    continue;
                }
                $case = new LaboratoryCase(['dentist_id' => $assignment->dentist_id, 'laboratory_id' => $laboratory->id, 'work_type' => 'Demo crown']);
                if (! $case->forceFill(['clinic_id' => $clinicId, 'branch_id' => $assignment->branch_id, 'patient_id' => $assignment->patient_id,
                    'case_no' => 'DEMO-CASE', 'status' => 'ordered', 'created_at' => now()->utc()->format('Y-m-d H:i:s')])->save()) {
                    throw new \RuntimeException('Laboratory case seed cancelled.');
                }
                $audit->record('clinic.laboratory_case_seeded', 'laboratory_case', $case->id, source: 'console', clinicId: $clinicId, scope: 'clinic');
            }
        });
    }
}
