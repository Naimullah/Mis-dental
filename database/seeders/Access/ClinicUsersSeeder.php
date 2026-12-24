<?php

namespace Database\Seeders\Access;

use App\Services\Permissions\PermissionCatalog;
use App\Services\Roles\RoleCatalog;
use Database\Seeders\ClinicAdminSeeder;
use Database\Seeders\ClinicSubAdminSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Local, opt-in clinic access setup for onboarded demo clinics.
 * php artisan db:seed --class="Database\Seeders\Access\ClinicUsersSeeder"
 */
final class ClinicUsersSeeder extends Seeder
{
    public function run(PermissionCatalog $permissions, RoleCatalog $roles): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Clinic demo accounts require local or testing mode.');
        }

        DB::transaction(function () use ($permissions, $roles): void {
            $this->syncClinicAccess($permissions, $roles);
            $this->call([ClinicAdminSeeder::class, ClinicSubAdminSeeder::class]);
            $this->callWith(DemoRoleUsersSeeder::class, ['preserveExisting' => true]);
        }, 3);
    }

    private function syncClinicAccess(PermissionCatalog $permissions, RoleCatalog $roles): void
    {
        $original = [
            'permissions.definitions' => config('permissions.definitions'),
            'roles.definitions' => config('roles.definitions'),
            'role-permission-matrix' => config('role-permission-matrix'),
        ];
        $catalog = collect($original['permissions.definitions'])
            ->filter(fn ($row) => str_starts_with($row['code'], 'clinic.'))->values();
        $templates = collect($original['roles.definitions'])->where('scope', 'clinic')->values();
        $matrix = array_intersect_key($original['role-permission-matrix'], array_flip($templates->pluck('code')->all()));

        // Expand clinic.* against source-controlled codes only. Retired database-only codes stay unassigned.
        $allowed = $catalog->pluck('code')->all();
        if (($matrix['clinic_admin'] ?? null) === ['clinic.*']) {
            $matrix['clinic_admin'] = $allowed;
        }
        foreach ($matrix as $codes) {
            if (array_diff($codes, $allowed)) {
                throw new RuntimeException('Clinic role references an unknown or non-clinic permission.');
            }
        }

        try {
            config([
                'permissions.definitions' => $catalog->all(),
                'roles.definitions' => $templates->all(),
                'role-permission-matrix' => $matrix,
            ]);
            $permissions->sync(true);
            $roles->sync(true);
            $this->call(ClinicRolePermissionSeeder::class);
        } finally {
            config($original);
        }
    }
}
