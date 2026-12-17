<?php

namespace Database\Seeders\Patients;

use Illuminate\Database\Seeder;
use Database\Seeders\Staff\StaffSeeder;
use Database\Seeders\GenderSeeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Step 6b: three clearly fictional demo patients per demo clinic, with registration access grant,
 * one phone method and one emergency contact. Local/testing environments only.
 * Idempotent. Run with: php artisan db:seed --class="Database\Seeders\Patients\DemoPatientSeeder"
 */
class DemoPatientSeeder extends Seeder
{
    /** [first, last, gender, birth date, phone] */
    private const PATIENTS = [
        ['Demo', 'Patient One', 'male', '1990-05-10', '+93700100001'],
        ['Demo', 'Patient Two', 'female', '1985-11-02', '+93700100002'],
        ['Demo', 'Patient Three', 'female', '2001-03-21', '+93700100003'],
    ];

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo patients may only be seeded in local or testing environments.');
        }

        $this->call([GenderSeeder::class, StaffSeeder::class]);

        $actor = DB::table('users')
            ->join('user_roles', 'user_roles.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'platform_admin')->orderBy('users.id')->value('users.id');
        if ($actor === null) {
            $this->command?->warn('No platform_admin user found: demo patients were skipped.');

            return;
        }

        DB::transaction(function () use ($actor): void {
            $now = now()->format('Y-m-d H:i:s');

            foreach (DB::table('clinics')->whereIn('code', ['DEMO-KABUL', 'DEMO-HERAT'])->get() as $clinic) {
                $branchId = DB::table('clinic_branches')->where(['clinic_id' => $clinic->id, 'code' => 'MAIN'])->value('id');

                foreach (self::PATIENTS as $index => [$first, $last, $gender, $birth, $phone]) {
                    $number = sprintf('PT-%06d', $index + 1);
                    if (DB::table('patients')->where(['clinic_id' => $clinic->id, 'patient_no' => $number])->exists()) {
                        continue;
                    }

                    $patientId = DB::table('patients')->insertGetId([
                        'clinic_id' => $clinic->id, 'patient_no' => $number, 'registered_at_branch_id' => $branchId,
                        'first_name' => $first, 'last_name' => $last, 'gender_code' => $gender,
                        'birth_date' => $birth, 'birth_date_precision' => 'exact',
                        'preferred_locale_code' => $clinic->default_locale_code, 'status' => 'active',
                        'created_by' => $actor, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    DB::table('patient_branch_access')->insert([
                        'clinic_id' => $clinic->id, 'patient_id' => $patientId, 'branch_id' => $branchId,
                        'grant_basis' => 'registration', 'purpose' => 'registration', 'grant_status' => 'active',
                        'granted_by' => $actor, 'granted_at' => $now,
                    ]);
                    DB::table('patient_communication_methods')->insert([
                        'clinic_id' => $clinic->id, 'patient_id' => $patientId, 'method_type' => 'phone',
                        'value' => $phone, 'normalized_value' => $phone, 'is_primary' => true,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    DB::table('patient_contacts')->insert([
                        'clinic_id' => $clinic->id, 'patient_id' => $patientId, 'contact_name' => 'Demo Relative',
                        'relationship' => 'other_relative', 'contact_type' => 'relative', 'phone_e164' => '+93700200001',
                        'is_emergency' => true, 'is_primary' => true, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }

                // The counter may only be created once and then advanced one step at a time.
                if (! DB::table('patient_number_sequences')->where('clinic_id', $clinic->id)->exists()) {
                    DB::table('patient_number_sequences')->insert(['clinic_id' => $clinic->id, 'last_value' => count(self::PATIENTS)]);
                }
            }
        });
    }
}
