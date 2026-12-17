<?php

namespace App\Console\Commands;

use App\Services\RolePermissions\RolePermissionMatrixSync;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class SyncRolePermissions extends Command
{
    protected $signature = 'role-permissions:sync
        {--apply : Write the changes (default is a preview)}
        {--prune : Also remove grants that are not listed, for the listed roles only}';

    protected $description = 'Preview or apply the role → permission matrix (config/role-permission-matrix.php)';

    public function handle(RolePermissionMatrixSync $sync): int
    {
        $apply = (bool) $this->option('apply');

        try {
            $changes = $sync->sync($apply, (bool) $this->option('prune'));
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $this->error($field.' — '.$message);
                }
            }

            return self::FAILURE;
        }

        $this->info($apply ? 'Role permissions synchronized.' : 'Preview of role permission changes (nothing written).');
        $this->line('Grant: '.(implode(', ', $changes['add']) ?: 'none'));
        $this->line('Revoke: '.(implode(', ', $changes['remove']) ?: 'none'));

        return self::SUCCESS;
    }
}
