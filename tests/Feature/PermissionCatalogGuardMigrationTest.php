<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PermissionCatalogGuardMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guard_migration_rolls_back_and_reapplies_without_changing_records(): void
    {
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        $migration = require database_path(
            'migrations/access/2026_12_02_071335_protect_permission_catalog_integrity.php'
        );

        DB::table('permissions')->insert([
            'code' => 'custom.rollback_probe',
            'description' => 'Rollback probe',
            'sensitivity' => 'low',
        ]);

        $guards = [
            'permissions_validate_insert',
            'permissions_validate_update',
            'permissions_immutable_identity',
            'permissions_prevent_replacement',
            'permissions_protect_deletion',
            'protected_permission_codes_no_insert',
            'protected_permission_codes_no_update',
            'protected_permission_codes_no_delete',
        ];

        $records = fn (): array => DB::table('permissions')->orderBy('id')->get()
            ->map(fn (object $row): array => (array) $row)->all();
        $registry = fn (): array => DB::table('protected_permission_codes')
            ->orderBy('code')->pluck('code')->all();
        $schema = fn (): array => DB::table('sqlite_master')->orderBy('name')
            ->pluck('sql', 'name')->all();

        $originalRecords = $records();
        $originalRegistry = $registry();
        $originalSchema = $schema();

        foreach ($guards as $guard) {
            $this->assertArrayHasKey($guard, $originalSchema);
        }

        $migration->down();

        $this->assertFalse(Schema::hasTable('protected_permission_codes'));
        $this->assertSame($originalRecords, $records());

        $rolledBack = $schema();

        foreach ($guards as $guard) {
            $this->assertArrayNotHasKey($guard, $rolledBack);
        }

        // Only the guard objects (and the registry's own index) may disappear.
        foreach (array_diff_key($originalSchema, $rolledBack) as $name => $sql) {
            $this->assertTrue(
                in_array($name, $guards, true) || str_contains($name, 'protected_permission_codes'),
                "Rollback removed an unrelated object: {$name}"
            );
        }

        $migration->up();

        $this->assertSame($originalRecords, $records());
        $this->assertSame($originalRegistry, $registry());
        $this->assertEquals($originalSchema, $schema());
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Permission identifiers are immutable');

        DB::table('permissions')->where('code', 'custom.rollback_probe')
            ->update(['code' => 'custom.renamed']);
    }
}
