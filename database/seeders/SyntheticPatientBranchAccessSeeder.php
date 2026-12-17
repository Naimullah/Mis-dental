<?php

namespace Database\Seeders;

use App\Models\Clinics\Clinic;
use App\Models\Branches\ClinicBranch;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientBranchAccess;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class SyntheticPatientBranchAccessSeeder extends Seeder
{
    public function run(): void
    {
        $connection = DB::connection();
        if (! app()->environment('testing') || app()->configurationIsCached()
            || $connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:'
            || $connection->selectOne('PRAGMA database_list')->file !== ''
            || (int) $connection->selectOne('PRAGMA foreign_keys')->foreign_keys !== 1) {
            throw new RuntimeException('Synthetic branch grants require isolated in-memory SQLite with foreign keys enabled.');
        }

        $connection->transaction(function (): void {
            app(PermissionCatalog::class)->sync(true);
            DB::table('countries')->insertOrIgnore([
                'iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true,
            ]);
            DB::table('currencies')->insertOrIgnore([
                'code' => 'AFN', 'english_name' => 'Afghani', 'minor_units' => 2, 'is_active' => true,
            ]);
            foreach (['GRANT-FIXTURE', 'GRANT-ISOLATION'] as $code) {
                $clinic = Clinic::factory()->create(['code' => $code, 'status' => 'active']);
                $entity = DB::table('clinic_legal_entities')->insertGetId([
                    'clinic_id' => $clinic->id, 'country_code' => 'AF', 'legal_name' => 'Synthetic Dental Operator',
                    'registration_status' => 'registered', 'registration_number' => $code, 'registered_at' => '2020-01-01',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('clinic_settings')->insert([
                    'clinic_id' => $clinic->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $actor = User::factory()->create(['scope' => 'clinic', 'email' => strtolower($code).'@example.test']);
                $role = DB::table('roles')->insertGetId([
                    'clinic_id' => $clinic->id, 'code' => 'fixture_grant_admin',
                    'name' => 'Synthetic grant administrator', 'scope' => 'clinic',
                ]);
                $permissions = Permission::query()->whereIn('code', [
                    Permission::VIEW_PATIENTS, Permission::VIEW_PATIENT_BRANCH_ACCESS,
                    Permission::GRANT_PATIENT_BRANCH_ACCESS, Permission::REVOKE_PATIENT_BRANCH_ACCESS,
                    Permission::VIEW_SENSITIVE_PATIENT_DATA, Permission::UPDATE_PATIENTS,
                ])->pluck('id');
                DB::table('role_permissions')->insert($permissions->map(fn (int $id) => [
                    'role_id' => $role, 'permission_id' => $id,
                ])->all());

                $home = $this->branch($clinic, $actor, $role, $entity, 'HOME');
                $destination = $this->branch($clinic, $actor, $role, $entity, 'DEST');
                $patient = Patient::factory()->registeredAt($home, $actor, 'PT-000001')->create();
                $factory = PatientBranchAccess::factory()->forContext($patient, $destination, $actor);
                $expired = $factory->create([
                    'grant_basis' => 'registration', 'purpose' => 'registration',
                    'granted_at' => now('UTC')->subDays(2), 'expires_at' => now('UTC')->subDay(),
                ]);
                $expired->forceFill(['grant_status' => 'expired'])->saveOrFail();
                $revoked = $factory->create();
                $revoked->forceFill([
                    'grant_status' => 'revoked', 'revoked_by' => $actor->id, 'revoked_at' => now('UTC'),
                ])->saveOrFail();
                $factory->create();
            }
        });
    }

    private function branch(Clinic $clinic, User $actor, int $role, int $entity, string $code): ClinicBranch
    {
        $id = DB::table('clinic_branches')->insertGetId([
            'clinic_id' => $clinic->id, 'code' => $code, 'name' => 'Synthetic '.$code, 'status' => 'active',
            'legal_entity_id' => $entity, 'country_iso2' => 'AF', 'time_zone' => 'Asia/Kabul',
            'currency_code' => 'AFN', 'default_locale_code' => $clinic->default_locale_code,
        ]);
        $membership = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => $clinic->id, 'branch_id' => $id, 'user_id' => $actor->id,
            'status' => 'active', 'starts_at' => now('UTC')->subDay()->toDateTimeString(),
        ]);
        DB::table('user_branch_roles')->insert([
            'membership_id' => $membership, 'role_id' => $role, 'assigned_by' => $actor->id,
        ]);

        return ClinicBranch::query()->findOrFail($id);
    }
}
