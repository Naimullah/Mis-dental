<?php

namespace Database\Seeders\Prescriptions;

use App\Models\Branches\ClinicBranch;
use App\Models\Prescriptions\Prescription;
use App\Models\Prescriptions\PrescriptionSafetyReview;
use App\Models\Users\User;
use App\Policies\PrescriptionSafetyReviewPolicy;
use App\Services\Prescriptions\PrescriptionDirectory;
use App\Services\Prescriptions\PrescriptionSafetyReviewService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DemoPrescriptionSafetyReviewSeeder extends Seeder
{
    public function run(PrescriptionSafetyReviewService $reviews, PrescriptionSafetyReviewPolicy $policy, PrescriptionDirectory $directory): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo prescription safety reviews require a local or testing environment.');
        }

        foreach (DB::table('clinics')->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->pluck('id') as $clinic) {
            $branch = ClinicBranch::where('clinic_id', $clinic)->where('is_main_branch', true)->first();
            if (! $branch) {
                continue;
            }
            $row = Prescription::where(['clinic_id' => $clinic, 'branch_id' => $branch->id, 'status' => 'draft',
                'prescription_no' => 'DEMO-RX-001'])->whereIn('patient_id', DB::table('patients')->where([
                    'clinic_id' => $clinic, 'registered_at_branch_id' => $branch->id, 'patient_no' => 'PT-000001', 'first_name' => 'Demo',
                ])->select('id'))->first();
            if (! $row || PrescriptionSafetyReview::where(['clinic_id' => $clinic, 'prescription_id' => $row->id])->exists()) {
                continue;
            }
            $user = $directory->dentists($branch, now()->utc()->toDateTimeString())->where('d.id', $row->dentist_id)->value('e.user_id');
            $actor = $user ? User::where('id', $user)->first() : null;
            if ($actor && $policy->actions($actor, $branch, $row)['create']) {
                $version = $reviews->listing($actor, $branch, $row->id)['version'];
                $reviews->save($actor, $branch, $row->id, 'create', null, [
                    'version' => $version, 'warning_type' => 'other', 'finding_text' => 'Synthetic warning for manual review.',
                ]);
            }
        }
    }
}
