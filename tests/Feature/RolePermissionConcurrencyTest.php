<?php

namespace Tests\Feature;

use App\Models\Users\User;
use App\Services\RolePermissions\RolePermissionApprovalService;
use App\Services\RolePermissions\RolePermissionRequestService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class RolePermissionConcurrencyTest extends TestCase
{
    public static function stages(): array
    {
        return [
            'request' => ['request', 'pending'],
            'approval' => ['approve', 'approved'],
            'execution' => ['execute', 'consumed'],
        ];
    }

    #[DataProvider('stages')]
    public function test_two_sqlite_connections_cannot_repeat_a_workflow_stage(string $stage, string $status): void
    {
        $database = tempnam(sys_get_temp_dir(), 'role-permission-');
        $this->assertIsString($database);
        $barrier = $database.'.start';
        $workers = [];

        try {
            config([
                'database.default' => 'sqlite',
                'database.connections.sqlite.database' => $database,
                'database.connections.sqlite.url' => null,
            ]);
            DB::purge('sqlite');
            $this->artisan('migrate', ['--force' => true])->assertSuccessful();
            $owner = User::factory()->create();
            config(['role-permissions.owner_user_id' => $owner->id]);
            $this->actingAs($owner);
            $role = DB::table('roles')->insertGetId(['code' => 'concurrent_role', 'name' => 'Concurrent role', 'scope' => 'platform', 'is_system' => false]);
            $permission = DB::table('permissions')->insertGetId(['code' => 'platform.concurrent.read', 'description' => 'Concurrency fixture', 'sensitivity' => 'low']);
            $id = $stage === 'request'
                ? null
                : app(RolePermissionRequestService::class)->requestAssignment($role, $permission, 'Concurrency test reason');
            if ($stage === 'execute') {
                app(RolePermissionApprovalService::class)->approve($id, 'password');
            }

            foreach ([0, 1] as $index) {
                $worker = new Process([PHP_BINARY], base_path(), [
                    'APP_ENV' => 'testing',
                    'APP_KEY' => config('app.key'),
                    'DB_CONNECTION' => 'sqlite',
                    'DB_DATABASE' => $database,
                    'DB_URL' => '',
                    'ROLE_PERMISSION_OWNER_ID' => (string) $owner->id,
                    'RP_STAGE' => $stage,
                    'RP_ROLE' => (string) $role,
                    'RP_PERMISSION' => (string) $permission,
                    'RP_REQUEST' => (string) $id,
                    'RP_BARRIER' => $barrier,
                    'RP_READY' => $database.'.ready-'.$index,
                ], <<<'PHP'
                    <?php
                    require 'vendor/autoload.php';
                    $app = require 'bootstrap/app.php';
                    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                    $owner = App\Models\Users\User::query()->findOrFail((int) getenv('ROLE_PERMISSION_OWNER_ID'));
                    auth()->guard('web')->setUser($owner);
                    touch(getenv('RP_READY'));
                    for ($i = 0; $i < 400 && ! is_file(getenv('RP_BARRIER')); $i++) {
                        usleep(25000);
                    }
                    if (! is_file(getenv('RP_BARRIER'))) {
                        exit(3);
                    }
                    try {
                        $id = (int) getenv('RP_REQUEST');
                        match (getenv('RP_STAGE')) {
                            'request' => app(App\Services\RolePermissions\RolePermissionRequestService::class)
                                ->requestAssignment((int) getenv('RP_ROLE'), (int) getenv('RP_PERMISSION'), 'Concurrency test reason'),
                            'approve' => app(App\Services\RolePermissions\RolePermissionApprovalService::class)->approve($id, 'password'),
                            'execute' => app(App\Services\RolePermissions\RolePermissionAssignmentService::class)->executeApprovedAssignment($id),
                        };
                    } catch (Illuminate\Validation\ValidationException) {
                        exit(2);
                    }
                    PHP, 25);
                $worker->start();
                $workers[] = $worker;
            }

            for ($attempt = 0; $attempt < 400; $attempt++) {
                if (is_file($database.'.ready-0') && is_file($database.'.ready-1')) {
                    break;
                }
                usleep(25000);
            }
            $this->assertFileExists($database.'.ready-0');
            $this->assertFileExists($database.'.ready-1');
            touch($barrier);
            $results = array_map(fn (Process $worker): int => $worker->wait(), $workers);
            sort($results);
            $this->assertSame([0, 2], $results);
            $this->assertDatabaseCount('role_permissions', $stage === 'execute' ? 1 : 0);
            $this->assertDatabaseCount('role_permission_change_audits', $stage === 'execute' ? 1 : 0);
            $this->assertDatabaseCount('role_permission_change_requests', 1);
            $this->assertDatabaseHas('role_permission_change_requests', ['role_id' => $role, 'permission_id' => $permission, 'status' => $status]);
        } finally {
            foreach ($workers as $worker) {
                $worker->stop();
            }
            DB::purge('sqlite');
            foreach ([$barrier, $database.'.ready-0', $database.'.ready-1', $database] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }
}
