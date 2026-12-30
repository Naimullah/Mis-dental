<?php

namespace Tests\Support;

use App\Models\Branches\ClinicBranch;
use App\Models\DentistSchedules\DentistSchedule;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

trait BuildsAppointmentBranch
{
    /** A Monday at least ten days away, as a date. */
    private function monday(int $weeks = 0): string
    {
        return Carbon::now('UTC')->addDays(10)->next(Carbon::MONDAY)->addWeeks($weeks)->toDateString();
    }

    private function url(ClinicBranch $branch, string $suffix = ''): string
    {
        return "/clinics/{$branch->clinic_id}/branches/{$branch->id}/appointments{$suffix}";
    }

    private function newBranch(int $clinic, string $status = 'draft'): ClinicBranch
    {
        $this->ensureClinic($clinic);

        return ClinicBranch::query()->findOrFail(DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => 'B'.random_int(10, 99999), 'name' => 'Test branch', 'status' => $status]));
    }

    /** @return array{0: User, 1: ClinicBranch} */
    private function staff(int $clinic, ?array $permissions = null, ?ClinicBranch $branch = null): array
    {
        $branch ??= $this->newBranch($clinic);
        $user = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => $clinic, 'branch_id' => $branch->id, 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->format('Y-m-d H:i:s'), 'status' => 'active',
        ]);
        $role = DB::table('roles')->insertGetId(['code' => 'appt_'.$user->id, 'name' => 'Appointment staff', 'scope' => 'clinic', 'clinic_id' => $clinic, 'is_system' => false]);
        foreach ($permissions ?? self::ALL as $code) {
            $permission = Permission::query()->where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => User::factory()->create()->id]);

        return [$user, $branch];
    }

    private function dentist(int $clinic, ?ClinicBranch $branch, string $status = 'active', string $no = 'D-1'): int
    {
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        $type = DB::table('license_types')->where(['country_code' => 'AF', 'code' => 'DDS'])->value('id')
            ?? DB::table('license_types')->insertGetId(['country_code' => 'AF', 'code' => 'DDS', 'name' => 'Dentist license', 'applies_to' => 'practitioner']);
        $department = DB::table('departments')->where('clinic_id', $clinic)->value('id') ?? DB::table('departments')->insertGetId(['clinic_id' => $clinic, 'name' => 'Dental']);
        $position = DB::table('positions')->where('clinic_id', $clinic)->value('id') ?? DB::table('positions')->insertGetId(['clinic_id' => $clinic, 'department_id' => $department, 'title' => 'Dentist']);
        $employee = DB::table('employees')->insertGetId(['clinic_id' => $clinic, 'employee_no' => $no, 'department_id' => $department,
            'position_id' => $position, 'first_name' => 'Zahra'.$no, 'last_name' => 'Ahmadi', 'hire_date' => '2026-01-01',
            'employment_type' => 'permanent', 'status' => 'active']);
        $dentist = DB::table('dentists')->insertGetId(['clinic_id' => $clinic, 'employee_id' => $employee, 'professional_registration_no' => 'REG-'.$no,
            'license_country_code' => 'AF', 'license_type_id' => $type, 'professional_status' => $status]);
        if ($branch !== null) {
            DB::table('dentist_branch_assignments')->insert(['clinic_id' => $clinic, 'dentist_id' => $dentist, 'branch_id' => $branch->id, 'starts_on' => '2026-01-01', 'status' => 'active']);
            DentistSchedule::factory()->forDentist($clinic, $branch->id, $dentist)->active()->state(['effective_from' => '2026-01-01'])->create();
        }

        return $dentist;
    }

    private function patient(int $clinic, ClinicBranch $branch, string $no = 'PT-000001', string $status = 'active'): int
    {
        $user = User::factory()->create()->id;
        $now = now()->format('Y-m-d H:i:s');

        $id = DB::table('patients')->insertGetId(['clinic_id' => $clinic, 'patient_no' => $no, 'registered_at_branch_id' => $branch->id,
            'first_name' => 'Demo', 'last_name' => 'Patient'.$no, 'birth_date_precision' => 'unknown', 'status' => 'active',
            'created_by' => $user, 'created_at' => $now, 'updated_at' => $now]);
        if ($status !== 'active') {
            DB::table('patients')->where('id', $id)->update(['status' => $status]);
        }

        return $id;
    }

    private function service(int $clinic, int $minutes = 30, bool $active = true, string $code = 'SVC'): int
    {
        return DB::table('clinic_services')->insertGetId(['clinic_id' => $clinic, 'code' => $code, 'display_name' => 'Service '.$code,
            'default_duration_minutes' => $minutes, 'is_active' => $active ? 1 : 0]);
    }

    private function room(int $clinic, ClinicBranch $branch, string $code = 'ROOM-01', bool $active = true): int
    {
        return DB::table('clinic_rooms')->insertGetId(['clinic_id' => $clinic, 'branch_id' => $branch->id, 'code' => $code, 'name' => 'Room',
            'room_type' => 'TREATMENT', 'is_active' => $active ? 1 : 0]);
    }

    /** @return array<string, mixed> */
    private function input(int $patient, int $dentist, int $service, string $time = '08:00', array $override = []): array
    {
        return $override + ['patient_id' => $patient, 'dentist_id' => $dentist, 'clinic_service_id' => $service, 'source' => 'staff', 'status' => 'confirmed',
            'starts_at_local' => $this->monday().' '.$time];
    }

    /** Update input: the fixed patient, source and status are not sent. @return array<string, mixed> */
    private function edit(int $patient, int $dentist, int $service, string $time = '08:00', array $override = []): array
    {
        return array_diff_key($this->input($patient, $dentist, $service, $time, $override), ['patient_id' => 1, 'source' => 1, 'status' => 1]);
    }

    /** @return array{0: User, 1: ClinicBranch, 2: int, 3: int, 4: int} user, branch, patient, dentist, service */
    private function world(int $clinic = 41): array
    {
        [$user, $branch] = $this->staff($clinic);

        return [$user, $branch, $this->patient($clinic, $branch), $this->dentist($clinic, $branch), $this->service($clinic)];
    }
}
