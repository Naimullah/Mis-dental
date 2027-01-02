<?php

namespace Database\Seeders\Prescriptions;

use App\Models\Branches\ClinicBranch;
use App\Models\Users\User;
use App\Policies\PrescriptionPolicy;
use App\Services\Prescriptions\PrescriptionDirectory;
use App\Services\Prescriptions\PrescriptionService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DemoPrescriptionSeeder extends Seeder
{
    public function run(PrescriptionService $service, PrescriptionDirectory $directory, PrescriptionPolicy $policy): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo prescriptions require a local or testing environment.');
        }

        foreach (DB::table('clinics')->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->pluck('id') as $clinic) {
            $branch = ClinicBranch::where('clinic_id', $clinic)->where('is_main_branch', true)->first();
            if (! $branch || DB::table('prescriptions')->where(['clinic_id' => $clinic, 'prescription_no' => 'DEMO-RX-001'])->exists()) {
                continue;
            }
            $patient = DB::table('patients')->where(['clinic_id' => $clinic, 'registered_at_branch_id' => $branch->id,
                'patient_no' => 'PT-000001', 'first_name' => 'Demo', 'status' => 'active'])->value('id');
            $time = now()->utc()->toDateTimeString();
            $dentist = $directory->dentists($branch, $time)->whereNotNull('e.user_id')->orderBy('d.id')->first(['d.id', 'e.user_id']);
            $actor = $dentist ? User::where('id', $dentist->user_id)->first() : null;
            if (! $patient || ! $dentist || ! $actor || ! $policy->abilities($actor, $branch)['create']) {
                $this->command?->warn('Demo prescription skipped. A demo patient and authorized prescriber are required.');

                continue;
            }
            $service->perform($actor, $branch, 'create', null, ['patient_id' => $patient, 'dentist_id' => $dentist->id,
                'prescription_no' => 'DEMO-RX-001', 'prescribed_at' => $time]);
        }
    }
}
