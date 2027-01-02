<?php

namespace Tests\Feature;

use App\Models\Clinics\ClinicContact;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

final class SoftDeleteMigrationTest extends TestCase
{
    public function test_the_migration_reverses_without_losing_contacts_and_refuses_to_revive_removed_rows(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        // Exercise the historical rollback at its own boundary. Later forward-only
        // migrations retain triggers that depend on the deletion columns.
        $target = '2026_12_08_000000_add_soft_delete_to_removable_records';
        $migrator = app('migrator');
        $files = $migrator->getMigrationFiles($migrator->paths());
        $this->assertArrayHasKey($target, $files);
        foreach ($files as $name => $path) {
            if ($name >= $target) {
                break;
            }
            (require $path)->up();
        }
        $migration = require $files[$target];
        $migration->up();
        $this->ensureClinic(50);
        $insert = fn (string $number) => DB::table('clinic_contacts')->insertGetId([
            'clinic_id' => 50, 'contact_type' => 'phone', 'contact_value' => $number,
            'normalized_value' => $number, 'created_at' => now(),
        ]);
        $insert('+93700000001');
        $last = $insert('+93700000002');
        DB::table('clinic_contacts')->where('id', $last)->delete();

        $migration->down();
        $this->assertFalse(DB::getSchemaBuilder()->hasColumn('clinic_contacts', 'deleted_at'));
        $migration->up();
        $this->assertSame(['+93700000001'], ClinicContact::query()->pluck('normalized_value')->all());
        $next = $insert('+93700000003');
        $this->assertGreaterThan($last, $next, 'A used id is never handed out again.');

        ClinicContact::query()->findOrFail($next)->delete();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('clinic_contacts holds removed records');
        $migration->down();
    }
}
