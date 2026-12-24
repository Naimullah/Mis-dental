<?php

namespace Database\Seeders\Diagnoses;

use App\Models\Permissions\Permission;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Opt-in demo access so the diagnoses screen can be tried at the Kabul demo clinic. Local/testing only.
 * - Links the demo login `kabul_dentist` to the demo dentist's employee record (the diagnosing-dentist rule).
 * - Creates the clinic role `demo_diagnosing_dentist` (patient, examination, finding and diagnosis permissions) and gives
 *   it to that login at the main branch. System roles and the role matrix are not changed.
 * - Marks the three seeded diagnosis codes active, but only when DEMO_DIAGNOSIS_CODES_REVIEWED=true is set, which also
 *   lists them as reviewed in config/diagnosis-codes.php. That flag stands in for clinical review in demos only and is
 *   off by default; real clinics need a clinician's review.
 * Idempotent. Permissions that are missing from the catalog are reported (run the permission sync first). Needs
 * DemoRoleUsersSeeder (the demo login) and DemoDiagnosisSeeder's data. Writes a signed console audit for each change.
 * Run with: php artisan db:seed --class="Database\Seeders\Diagnoses\DemoDiagnosisAccessSeeder"
 */
class DemoDiagnosisAccessSeeder extends Seeder
{
    private const ROLE = 'demo_diagnosing_dentist';

    private const LOGIN = 'kabul_dentist';

    /** @var list<string> */
    private const PERMISSIONS = [
        Permission::VIEW_PATIENTS, Permission::VIEW_EXAMINATIONS, Permission::VIEW_DENTAL_FINDINGS,
        Permission::VIEW_DIAGNOSES, Permission::CREATE_DIAGNOSES, Permission::CONFIRM_DIAGNOSES,
        Permission::RESOLVE_DIAGNOSES, Permission::VOID_DIAGNOSES,
    ];

    public function run(AuditTrail $audit): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo diagnosis access may only be seeded in local or testing environments.');
        }
        if (! Schema::hasTable('diagnoses')) {
            return;
        }

        $clinic = DB::table('clinics')->where('code', 'DEMO-KABUL')->first(['id']);
        $branch = $clinic === null ? null : DB::table('clinic_branches')->where(['clinic_id' => $clinic->id, 'is_main_branch' => 1])
            ->where('status', '!=', 'closed')->first(['id']);
        $user = DB::table('users')->where('scope', 'clinic')->whereRaw('LOWER(username) = ?', [self::LOGIN])->first(['id']);
        $employee = $clinic === null ? null : DB::table('dentists')->where('clinic_id', $clinic->id)
            ->where('professional_registration_no', 'DEMO-DENT-'.$clinic->id)->where('professional_status', 'active')->value('employee_id');
        if ($clinic === null || $branch === null || $user === null || $employee === null) {
            $this->command?->warn('Demo clinic, main branch, kabul_dentist login or demo dentist is missing: demo diagnosis access was skipped. Run DemoDataSeeder (with SEED_DEMO_USERS_PASSWORD) first.');

            return;
        }
        $membership = DB::table('user_branch_memberships')->where(['clinic_id' => $clinic->id, 'branch_id' => $branch->id,
            'user_id' => $user->id, 'status' => 'active'])->value('id');
        if ($membership === null) {
            $this->command?->warn('kabul_dentist has no active membership at the main branch: demo diagnosis access was skipped.');

            return;
        }

        DB::transaction(function () use ($audit, $clinic, $user, $employee, $membership): void {
            $owner = DB::table('employees')->where('id', $employee)->value('user_id');
            if ($owner !== null && (int) $owner !== (int) $user->id) {
                throw new RuntimeException('The demo dentist employee record is already linked to another login.');
            }
            if ($owner === null && DB::table('employees')->where('user_id', $user->id)->doesntExist()) {
                DB::table('employees')->where('id', $employee)->update(['user_id' => $user->id]);
                $audit->record('demo.diagnosis_access.dentist_linked', 'employee', (int) $employee, source: 'console', clinicId: (int) $clinic->id, scope: 'clinic');
            }

            $role = DB::table('roles')->where(['code' => self::ROLE, 'scope' => 'clinic', 'clinic_id' => $clinic->id])->value('id');
            if ($role === null) {
                $role = DB::table('roles')->insertGetId(['code' => self::ROLE, 'name' => 'Demo diagnosing dentist', 'scope' => 'clinic',
                    'clinic_id' => $clinic->id, 'is_system' => false]);
                $audit->record('demo.diagnosis_access.role_created', 'role', (int) $role, source: 'console', clinicId: (int) $clinic->id, scope: 'clinic');
            }
            $catalog = DB::table('permissions')->whereIn('code', self::PERMISSIONS)->pluck('id', 'code');
            foreach (array_diff(self::PERMISSIONS, $catalog->keys()->all()) as $missing) {
                $this->command?->warn("Permission $missing is not in the catalog yet (run the permission sync); it was not granted.");
            }
            foreach ($catalog as $permissionId) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $permissionId]);
            }
            if (DB::table('user_branch_roles')->where(['membership_id' => $membership, 'role_id' => $role])->doesntExist()) {
                DB::table('user_branch_roles')->insert(['membership_id' => $membership, 'role_id' => $role, 'assigned_by' => $user->id]);
                $audit->record('demo.diagnosis_access.role_assigned', 'role', (int) $role, source: 'console', clinicId: (int) $clinic->id, scope: 'clinic');
            }

            $reviewed = (array) config('diagnosis-codes.reviewed_labels', []);
            $activated = DB::table('diagnosis_codes')->whereIn('code', array_keys($reviewed))->where('is_active', 0)->whereNull('deleted_at')
                ->get(['code', 'english_name'])->filter(fn ($row): bool => $reviewed[$row->code] === $row->english_name)->pluck('code');
            if ($activated->isNotEmpty()) {
                DB::table('diagnosis_codes')->whereIn('code', $activated)->update(['is_active' => 1]);
                $audit->record('demo.diagnosis_access.codes_activated', 'diagnosis_code', null, source: 'console', scope: 'platform');
            } elseif ($reviewed === []) {
                $this->command?->warn('No diagnosis code is listed as reviewed (set DEMO_DIAGNOSIS_CODES_REVIEWED=true for demo use): codes stay inactive.');
            }
        });
    }
}
