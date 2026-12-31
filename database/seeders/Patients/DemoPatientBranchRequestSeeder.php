<?php

namespace Database\Seeders\Patients;

use App\Enums\BranchStatus;
use App\Enums\PatientStatus;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientBranchRequest;
use App\Models\Users\User;
use App\Policies\PatientBranchRequestPolicy;
use App\Services\Patients\PatientBranchRequestService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** One synthetic draft per demo clinic that has two active branches. Nothing is submitted or accepted, so no access changes. */
final class DemoPatientBranchRequestSeeder extends Seeder
{
    public function run(PatientBranchRequestService $requests, PatientBranchRequestPolicy $policy): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo branch requests require a local or testing environment.');
        }
        foreach (DB::table('clinics')->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->orderBy('id')->pluck('id') as $clinicId) {
            if (PatientBranchRequest::query()->where('clinic_id', $clinicId)->exists()) {
                continue;
            }
            $branches = ClinicBranch::query()->where('clinic_id', $clinicId)->where('status', BranchStatus::Active->value)->orderBy('id')->get();
            foreach ($branches as $source) {
                $destination = $branches->first(fn (ClinicBranch $other) => $other->id !== $source->id && $other->country_iso2 === $source->country_iso2);
                $patient = Patient::query()->where('clinic_id', $clinicId)->where('registered_at_branch_id', $source->id)
                    ->where('status', PatientStatus::Active->value)->orderBy('id')->first();
                $actor = User::query()->whereIn('id', DB::table('user_branch_memberships')
                    ->where(['clinic_id' => $clinicId, 'branch_id' => $source->id])->select('user_id'))->orderBy('id')->get()
                    ->first(fn (User $user) => $policy->abilities($user, $source)['create']);
                if ($destination !== null && $patient !== null && $actor !== null) {
                    $requests->create($actor, $source, ['patient_no' => $patient->getAttribute('patient_no'),
                        'destination_branch_id' => $destination->id, 'request_type' => 'referral', 'purpose' => 'consultation']);
                    break;
                }
            }
        }
    }
}
