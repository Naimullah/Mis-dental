<?php

namespace Database\Seeders\Patients;

use App\Models\Patients\PatientDuplicateReview;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DemoPatientDuplicateReviewSeeder extends Seeder
{
    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo reviews require a local or testing environment.');
        }

        DB::transaction(function () use ($audit): void {
            $clinics = DB::table('clinics')->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->pluck('id');
            foreach ($clinics as $clinic) {
                $pair = DB::table('patients')->where('clinic_id', $clinic)->where('first_name', 'Demo')
                    ->where('status', 'active')->whereIn('patient_no', ['PT-000001', 'PT-000002'])
                    ->orderBy('patient_no')->lockForUpdate()->get(['id', 'registered_at_branch_id']);
                if ($pair->count() !== 2 || $pair[0]->registered_at_branch_id !== $pair[1]->registered_at_branch_id) {
                    continue;
                }
                $ids = $pair->pluck('id');
                // Never reopen a pair that has already had a demo decision.
                if (PatientDuplicateReview::query()->where('clinic_id', $clinic)->whereIn('candidate_patient_id', $ids)
                    ->whereIn('matched_patient_id', $ids)->exists()) {
                    continue;
                }
                $id = PatientDuplicateReview::query()->insertGetId([
                    'clinic_id' => $clinic, 'candidate_patient_id' => $pair[0]->id, 'matched_patient_id' => $pair[1]->id,
                ]);
                $audit->record('patient_duplicate_review.opened', 'patient_duplicate_review', $id, source: 'console', clinicId: $clinic);
            }
        });
    }
}
