<?php

namespace Database\Seeders\Staff;

use Database\Seeders\Subscriptions\SubscriptionSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Step 6a: demo departments, positions, employees, dentists and branch assignments for the two demo clinics.
 * Employees are not linked to user accounts. Names, registration numbers are fictional.
 * Idempotent. Run with: php artisan db:seed --class="Database\Seeders\Staff\StaffSeeder"
 */
class StaffSeeder extends Seeder
{
    private const DEPARTMENTS = [
        'Dentistry' => ['fa-AF' => 'دندانپزشکی', 'ps-AF' => 'د غاښونو څانګه'],
        'Administration' => ['fa-AF' => 'اداره', 'ps-AF' => 'اداره'],
    ];

    /** title => [department, dari, pashto] */
    private const POSITIONS = [
        'Dentist' => ['Dentistry', 'دندانپزشک', 'د غاښ ډاکټر'],
        'Dental assistant' => ['Dentistry', 'دستیار دندانپزشک', 'د غاښ مرستیال'],
        'Receptionist' => ['Administration', 'مسئول پذیرش', 'د استقبال مسؤل'],
    ];

    /** clinic code => employees [no, first, last, position, type] */
    private const EMPLOYEES = [
        'DEMO-KABUL' => [
            ['EMP-001', 'Demo', 'Dentist Kabul', 'Dentist', 'permanent'],
            ['EMP-002', 'Demo', 'Receptionist Kabul', 'Receptionist', 'permanent'],
        ],
        'DEMO-HERAT' => [
            ['EMP-001', 'Demo', 'Dentist Herat', 'Dentist', 'permanent'],
            ['EMP-002', 'Demo', 'Receptionist Herat', 'Receptionist', 'permanent'],
        ],
    ];

    public function run(): void
    {
        $this->call(SubscriptionSeeder::class);

        DB::transaction(function (): void {
            $licenseTypeId = DB::table('license_types')->where(['country_code' => 'AF', 'code' => 'DENTAL_PRACTICE'])->value('id');

            foreach (self::EMPLOYEES as $clinicCode => $employees) {
                $clinicId = DB::table('clinics')->where('code', $clinicCode)->value('id');
                $branchId = DB::table('clinic_branches')->where(['clinic_id' => $clinicId, 'code' => 'MAIN'])->value('id');

                $departments = [];
                foreach (self::DEPARTMENTS as $name => $translations) {
                    $id = DB::table('departments')->where(['clinic_id' => $clinicId, 'name' => $name])->value('id')
                        ?? DB::table('departments')->insertGetId(['clinic_id' => $clinicId, 'name' => $name, 'is_active' => true]);
                    $departments[$name] = $id;
                    foreach (['en' => $name] + $translations as $locale => $display) {
                        DB::table('department_translations')->insertOrIgnore([
                            'clinic_id' => $clinicId, 'department_id' => $id, 'locale_code' => $locale, 'display_name' => $display,
                        ]);
                    }
                }

                $positions = [];
                foreach (self::POSITIONS as $title => [$department, $dari, $pashto]) {
                    $id = DB::table('positions')->where(['clinic_id' => $clinicId, 'title' => $title])->value('id')
                        ?? DB::table('positions')->insertGetId([
                            'clinic_id' => $clinicId, 'department_id' => $departments[$department], 'title' => $title, 'is_active' => true,
                        ]);
                    $positions[$title] = $id;
                    foreach (['en' => $title, 'fa-AF' => $dari, 'ps-AF' => $pashto] as $locale => $display) {
                        DB::table('position_translations')->insertOrIgnore([
                            'clinic_id' => $clinicId, 'position_id' => $id, 'locale_code' => $locale, 'display_name' => $display,
                        ]);
                    }
                }

                foreach ($employees as [$number, $first, $last, $position, $type]) {
                    $employeeId = DB::table('employees')->where(['clinic_id' => $clinicId, 'employee_no' => $number])->value('id');
                    if ($employeeId === null) {
                        $departmentName = self::POSITIONS[$position][0];
                        $employeeId = DB::table('employees')->insertGetId([
                            'clinic_id' => $clinicId, 'employee_no' => $number, 'department_id' => $departments[$departmentName],
                            'position_id' => $positions[$position], 'first_name' => $first, 'last_name' => $last,
                            'hire_date' => '2026-01-01', 'employment_type' => $type, 'status' => 'active',
                        ]);
                        DB::table('employee_branch_assignments')->insert([
                            'clinic_id' => $clinicId, 'employee_id' => $employeeId, 'branch_id' => $branchId,
                            'position_id' => $positions[$position], 'starts_on' => '2026-01-01', 'is_primary' => true, 'status' => 'active',
                        ]);
                    }

                    if (! DB::table('employee_salary_structures')->where(['clinic_id' => $clinicId, 'employee_id' => $employeeId])->exists()) {
                        DB::table('employee_salary_structures')->insert([
                            'clinic_id' => $clinicId, 'employee_id' => $employeeId, 'currency_code' => 'AFN',
                            'base_salary' => '25000.0000', 'fixed_allowance' => '1500.0000', 'effective_from' => '2026-01-01',
                        ]);
                    }

                    if ($position === 'Dentist' && ! DB::table('dentists')->where('employee_id', $employeeId)->exists()) {
                        $dentistId = DB::table('dentists')->insertGetId([
                            'clinic_id' => $clinicId, 'employee_id' => $employeeId,
                            'professional_registration_no' => 'DEMO-DENT-'.$clinicId, 'license_country_code' => 'AF',
                            'license_type_id' => $licenseTypeId, 'license_valid_until' => '2030-12-31', 'professional_status' => 'active',
                        ]);
                        DB::table('dentist_branch_assignments')->insert([
                            'clinic_id' => $clinicId, 'dentist_id' => $dentistId, 'branch_id' => $branchId,
                            'starts_on' => '2026-01-01', 'status' => 'active',
                        ]);
                    }
                }
            }
        });
    }
}
