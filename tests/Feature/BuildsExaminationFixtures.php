<?php

namespace Tests\Feature;

use App\Models\Users\User;
use Illuminate\Support\Facades\DB;

trait BuildsExaminationFixtures
{
    /** @return array<string, int> */
    private function fixture(int $clinic, bool $main = false, string $branchCode = 'MAIN'): array
    {
        $this->ensureClinic($clinic);
        $user = User::factory()->create()->id;
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => $branchCode, 'name' => 'Test', 'is_main_branch' => $main ? 1 : 0, 'status' => 'draft']);
        $now = now()->format('Y-m-d H:i:s');
        $patientNo = 0;
        $patients = [];
        foreach ([1, 2, 3] as $n) {
            $patients[] = DB::table('patients')->insertGetId(['clinic_id' => $clinic, 'patient_no' => sprintf('PT-%06d', ++$patientNo), 'registered_at_branch_id' => $branch,
                'first_name' => 'Demo', 'last_name' => 'Patient'.$n, 'birth_date_precision' => 'unknown', 'status' => 'active',
                'created_by' => $user, 'created_at' => $now, 'updated_at' => $now]);
        }
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        $type = DB::table('license_types')->where(['country_code' => 'AF', 'code' => 'DDS'])->value('id')
            ?? DB::table('license_types')->insertGetId(['country_code' => 'AF', 'code' => 'DDS', 'name' => 'Dentist license', 'applies_to' => 'practitioner']);
        $department = DB::table('departments')->insertGetId(['clinic_id' => $clinic, 'name' => 'Dental']);
        $position = DB::table('positions')->insertGetId(['clinic_id' => $clinic, 'department_id' => $department, 'title' => 'Dentist']);
        $employee = DB::table('employees')->insertGetId(['clinic_id' => $clinic, 'employee_no' => 'E-1', 'department_id' => $department,
            'position_id' => $position, 'first_name' => 'Demo', 'last_name' => 'Dentist', 'hire_date' => '2026-01-01', 'employment_type' => 'permanent', 'status' => 'active']);
        $dentist = DB::table('dentists')->insertGetId(['clinic_id' => $clinic, 'employee_id' => $employee, 'professional_registration_no' => 'DEMO-DENT-'.$clinic,
            'license_country_code' => 'AF', 'license_type_id' => $type, 'professional_status' => 'active']);
        DB::table('dentist_branch_assignments')->insert(['clinic_id' => $clinic, 'dentist_id' => $dentist, 'branch_id' => $branch, 'starts_on' => '2026-01-01', 'status' => 'active']);
        $service = DB::table('clinic_services')->insertGetId(['clinic_id' => $clinic, 'code' => 'SVC-'.$clinic, 'display_name' => 'Service', 'default_duration_minutes' => 30, 'is_active' => 1]);
        $room = DB::table('clinic_rooms')->insertGetId(['clinic_id' => $clinic, 'branch_id' => $branch, 'code' => 'ROOM-01', 'name' => 'Room', 'room_type' => 'TREATMENT']);

        return ['clinic' => $clinic, 'branch' => $branch, 'patient' => $patients[0], 'patient2' => $patients[1], 'patient3' => $patients[2],
            'dentist' => $dentist, 'service' => $service, 'room' => $room, 'user' => $user];
    }

    /**
     * @param  array<string, int>  $f
     * @param  array<string, mixed>  $override
     */
    private function appointment(array $f, int $n = 1, array $override = []): int
    {
        return DB::table('appointments')->insertGetId($override + ['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $f['patient'],
            'dentist_id' => $f['dentist'], 'room_id' => null, 'clinic_service_id' => $f['service'], 'appointment_no' => sprintf('AP-%06d', $n + $f['clinic'] * 100),
            'starts_at' => '2026-12-19 0'.min(9, $n + 2).':00:00', 'ends_at' => '2026-12-19 0'.min(9, $n + 2).':30:00', 'status' => 'confirmed', 'source' => 'staff',
            'pending_expires_at' => null, 'reason' => null, 'created_by' => $f['user'], 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);
    }
}
