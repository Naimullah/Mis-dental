<?php

namespace Database\Seeders\Laboratory;

use App\Models\Laboratory\LaboratoryCase;
use App\Models\Laboratory\LaboratoryCaseTooth;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Opt-in demo data: two upper front teeth on each demo case that is still ordered. Local and test only. */
final class LaboratoryCaseToothSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        DB::transaction(function () use ($audit): void {
            $teeth = DB::table('teeth')->whereIn('tooth_code', ['11', '21'])->orderBy('tooth_code')->pluck('id');
            foreach (LaboratoryCase::where(['case_no' => 'DEMO-CASE', 'status' => 'ordered'])->get() as $case) {
                if (LaboratoryCaseTooth::where(['clinic_id' => $case->clinic_id, 'case_id' => $case->id])->exists()) {
                    continue;
                }
                foreach ($teeth as $tooth) {
                    DB::table('laboratory_case_teeth')->insert(['case_id' => $case->id, 'tooth_id' => $tooth, 'clinic_id' => $case->clinic_id]);
                    $log = $audit->record('clinic.laboratory_case_tooth_seeded', 'laboratory_case_tooth', $case->id, source: 'console',
                        clinicId: $case->clinic_id, scope: 'clinic');
                    $audit->recordChanges($log, ['tooth_id' => [null, (string) $tooth]]);
                }
            }
        });
    }
}
