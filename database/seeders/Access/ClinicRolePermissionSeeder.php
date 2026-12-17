<?php

namespace Database\Seeders\Access;

use App\Services\RolePermissions\RolePermissionMatrixSync;
use Illuminate\Database\Seeder;

/**
 * Applies config/role-permission-matrix.php (additive, no pruning). Local/testing only: the sync
 * itself refuses production. Run with: php artisan db:seed --class="Database\Seeders\Access\ClinicRolePermissionSeeder"
 */
class ClinicRolePermissionSeeder extends Seeder
{
    public function run(RolePermissionMatrixSync $sync): void
    {
        $changes = $sync->sync(apply: true, prune: false);
        $this->command?->info('Role permissions: '.count($changes['add']).' grants added.');
    }
}
