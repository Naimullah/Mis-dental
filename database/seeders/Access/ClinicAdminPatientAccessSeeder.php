<?php

namespace Database\Seeders\Access;

use App\Models\Permissions\Permission;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * LOCAL SHORTCUT: grants the patient permissions to the clinic_admin system role directly,
 * bypassing the owner-approved change-request workflow. Audit entries are still written.
 * Local environment and the local SQLite database only; idempotent.
 * Run with: php artisan db:seed --class="Database\Seeders\Access\ClinicAdminPatientAccessSeeder"
 */
class ClinicAdminPatientAccessSeeder extends Seeder
{
    private const CODES = [
        Permission::VIEW_PATIENTS,
        Permission::CREATE_PATIENTS,
        Permission::UPDATE_PATIENTS,
        Permission::VIEW_SENSITIVE_PATIENT_DATA,
        Permission::VIEW_PATIENT_BRANCH_ACCESS,
    ];

    public function run(AuditTrail $audit): void
    {
        $path = realpath(database_path('database.sqlite'));
        if (! app()->environment('local') || DB::connection()->getDriverName() !== 'sqlite'
            || $path === false || $path !== realpath(DB::connection()->getDatabaseName())) {
            throw new RuntimeException('This shortcut is for the local SQLite database only.');
        }

        DB::transaction(function () use ($audit): void {
            $role = DB::table('roles')->where(['code' => 'clinic_admin', 'scope' => 'clinic'])->whereNull('clinic_id')->first();
            if ($role === null) {
                throw new RuntimeException('System role clinic_admin is missing. Run php artisan roles:sync --apply first.');
            }
            foreach (self::CODES as $code) {
                $permission = DB::table('permissions')->where('code', $code)->whereNull('deleted_at')->first();
                if ($permission === null) {
                    throw new RuntimeException("Permission {$code} is missing. Run php artisan permissions:sync --apply first.");
                }
                $inserted = DB::table('role_permissions')->insertOrIgnore(['role_id' => $role->id, 'permission_id' => $permission->id]);
                if ($inserted) {
                    $audit->record('permission.granted', 'role_permission', "{$role->id}:{$permission->id}", source: 'console');
                }
            }
        });
    }
}
