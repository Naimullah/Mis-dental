<?php

namespace Database\Seeders\Patients;

use App\Models\Branches\ClinicBranch;
use App\Models\Users\User;
use App\Policies\PatientToothEventPolicy;
use App\Services\Patients\PatientToothEventService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DemoPatientToothEventSeeder extends Seeder
{
    public function run(PatientToothEventService $events, PatientToothEventPolicy $policy): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo tooth events require a local or testing environment.');
        }

        $approved = config('tooth-status-codes.reviewed_labels', []);
        $code = DB::table('tooth_status_codes')->where('is_active', true)->whereNull('deleted_at')
            ->whereIn('code', array_keys($approved))->orderBy('code')->get(['code', 'english_name'])
            ->first(fn ($row) => $approved[$row->code] === $row->english_name)?->code;
        $tooth = DB::table('teeth')->where('tooth_code', '11')->value('id');
        if ($code === null || ! $tooth) {
            $this->command?->warn('Demo tooth events skipped. No reviewed active status or demo tooth.');

            return;
        }

        foreach (DB::table('clinics')->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->pluck('id') as $clinic) {
            $branch = ClinicBranch::where('clinic_id', $clinic)->where('is_main_branch', true)->first();
            if (! $branch) {
                continue;
            }
            $patient = DB::table('patients')->where(['clinic_id' => $clinic, 'registered_at_branch_id' => $branch->id,
                'patient_no' => 'PT-000001', 'first_name' => 'Demo', 'status' => 'active'])->value('id');
            if (! $patient) {
                continue;
            }
            $owner = ['clinic_id' => $clinic, 'branch_id' => $branch->id, 'patient_id' => $patient];
            $exam = DB::table('examinations')->where($owner)->whereIn('status', ['signed', 'amended'])->orderBy('id')->first(['id', 'dentist_id']);
            if (! $exam || DB::table('patient_tooth_events')->where($owner)->exists()) {
                continue;
            }
            $userId = DB::table('dentists as d')->join('employees as e', 'e.id', '=', 'd.employee_id')
                ->where(['d.clinic_id' => $clinic, 'e.clinic_id' => $clinic, 'd.id' => $exam->dentist_id,
                    'd.professional_status' => 'active', 'e.status' => 'active'])->value('e.user_id');
            $actor = $userId ? User::where('id', $userId)->first() : null;
            if ($actor && $policy->create($actor, $branch)) {
                $events->append($actor, $branch, $patient, ['examination_id' => $exam->id, 'tooth_id' => $tooth, 'tooth_status_code' => $code]);
            }
        }
    }
}
