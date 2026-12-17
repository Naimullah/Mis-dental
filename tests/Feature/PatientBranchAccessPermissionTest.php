<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PatientBranchAccessPermissionTest extends TestCase
{
    use RefreshDatabase;

    private const CODES = [
        Permission::VIEW_PATIENT_BRANCH_ACCESS,
        Permission::GRANT_PATIENT_BRANCH_ACCESS,
        Permission::REVOKE_PATIENT_BRANCH_ACCESS,
    ];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());

        $connection = DB::connection();

        $this->assertSame('sqlite', $connection->getConfig('driver'));
        $this->assertSame(':memory:', $connection->getConfig('database'));
        $this->assertSame(':memory:', $connection->getDatabaseName());

        $this->assertEmpty($connection->getConfig('read'));
        $this->assertEmpty($connection->getConfig('write'));

        $this->assertSame(
            1,
            (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys
        );
    }

    public function test_approved_permission_definitions_exist(): void
    {
        $definitions = collect(
            config('permissions.definitions', [])
        );

        foreach (self::CODES as $code) {
            $matches = $definitions->where('code', $code);

            $this->assertCount(1, $matches);

            $definition = $matches->first();

            $this->assertSame('high', $definition['sensitivity']);

            $this->assertNotEmpty($definition['description']);
        }
    }

    public function test_permission_preview_does_not_write(): void
    {
        $before = DB::table('permissions')->count();

        $this->artisan('permissions:sync')
            ->assertSuccessful();

        $this->assertDatabaseCount('permissions', $before);

        foreach (self::CODES as $code) {
            $this->assertDatabaseMissing('permissions', [
                'code' => $code,
            ]);
        }
    }

    public function test_permissions_can_be_synchronized(): void
    {
        $rolesBefore = DB::table('role_permissions')->count();

        $this->artisan('permissions:sync', [
            '--apply' => true,
        ])->assertSuccessful();

        foreach (self::CODES as $code) {
            $this->assertDatabaseHas('permissions', [
                'code' => $code,
                'sensitivity' => 'high',
                'deleted_at' => null,
            ]);

            $permission = Permission::query()
                ->where('code', $code)
                ->firstOrFail();

            $this->assertDatabaseHas('audit_logs', [
                'action' => 'permission.catalog_synced',
                'entity_id' => (string) $permission->id,
            ]);
        }

        $this->assertDatabaseCount(
            'role_permissions',
            $rolesBefore
        );
    }

    public function test_repeated_sync_preserves_permission_ids(): void
    {
        $this->artisan('permissions:sync', [
            '--apply' => true,
        ])->assertSuccessful();

        $original = Permission::query()
            ->whereIn('code', self::CODES)
            ->orderBy('code')
            ->pluck('id', 'code')
            ->all();

        $this->assertCount(3, $original);

        $this->artisan('permissions:sync', [
            '--apply' => true,
        ])->assertSuccessful();

        $current = Permission::query()
            ->whereIn('code', self::CODES)
            ->orderBy('code')
            ->pluck('id', 'code')
            ->all();

        $this->assertSame($original, $current);
    }

    public function test_permissions_cannot_be_physically_deleted(): void
    {
        $this->artisan('permissions:sync', [
            '--apply' => true,
        ])->assertSuccessful();

        foreach (self::CODES as $code) {
            try {
                DB::transaction(fn () => DB::table('permissions')
                    ->where('code', $code)
                    ->delete());

                $this->fail('Protected permission was deleted.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString(
                    'Protected permission cannot be deleted',
                    $exception->getMessage()
                );
            }

            $this->assertDatabaseHas('permissions', [
                'code' => $code,
                'deleted_at' => null,
            ]);
        }
    }

    public function test_permissions_cannot_be_soft_deleted(): void
    {
        $this->artisan('permissions:sync', [
            '--apply' => true,
        ])->assertSuccessful();

        foreach (self::CODES as $code) {
            try {
                DB::transaction(fn () => DB::table('permissions')
                    ->where('code', $code)
                    ->update([
                        'deleted_at' => now(),
                    ]));

                $this->fail('Protected permission was soft deleted.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString(
                    'Protected permission cannot be deleted',
                    $exception->getMessage()
                );
            }

            $this->assertDatabaseHas('permissions', [
                'code' => $code,
                'deleted_at' => null,
            ]);
        }
    }
}
