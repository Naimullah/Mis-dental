<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\ToothStatusCodes\ToothStatusCode;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\ToothStatusCodes\ToothStatusCodeSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class ToothStatusCodeSchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    private function refuses(callable $do, string $why): void
    {
        try {
            $do();
            $this->fail("Expected refusal: $why");
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    /** @param array<string, mixed> $over */
    private function insert(array $over = []): int
    {
        return DB::table('tooth_status_codes')->insertGetId(array_merge(['code' => 'TEST_01', 'english_name' => 'Example'], $over));
    }

    public function test_replay_columns_defaults_factory_and_populated_rollback_guard(): void
    {
        $migration = require glob(database_path('migrations/*/2026_12_17_160000_create_tooth_status_codes_table.php'))[0];
        $migration->down();
        $this->assertFalse(Schema::hasTable('tooth_status_codes'));
        $migration->up();
        $this->assertSame(['id', 'code', 'english_name', 'is_active', 'created_at', 'updated_at', 'deleted_at'], Schema::getColumnListing('tooth_status_codes'));

        $this->insert(['code' => str_repeat('A', 40), 'english_name' => str_repeat('X', 160)]);
        $first = ToothStatusCode::sole();
        $this->assertFalse($first->is_active, 'new rows are inactive by default');
        $second = ToothStatusCode::factory()->create();
        $this->assertGreaterThan($first->getKey(), $second->getKey());
        $this->assertFalse($second->is_active);
        $this->assertNotContains($second->code, ToothStatusCode::PROTECTED_CODES);

        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_invalid_values_and_duplicate_codes_are_rejected(): void
    {
        $this->insert();
        foreach ([
            ['code' => 'TEST_01'], ['code' => 'test_02'], ['code' => 'TEST-03'], ['code' => 'TEST 04'], ['code' => ''], ['code' => str_repeat('A', 41)], ['code' => "AB\0C"], ['code' => 'ÄÖ_1'],
            ['code' => 'TEST_05', 'english_name' => ''], ['code' => 'TEST_05', 'english_name' => ' padded '], ['code' => 'TEST_05', 'english_name' => str_repeat('X', 161)],
            ['code' => 'TEST_05', 'english_name' => "bad\0name"], ['code' => 'TEST_05', 'is_active' => 2], ['code' => 'TEST_05', 'is_active' => 'yes'], ['code' => 'TEST_05', 'english_name' => null],
        ] as $bad) {
            $this->refuses(fn () => $this->insert($bad), json_encode($bad));
        }
        $this->assertSame(1, DB::table('tooth_status_codes')->count());
        $this->insert(['code' => 'A', 'english_name' => 'B']);
        $this->insert(['code' => '0_9', 'english_name' => 'دندان']);
        $this->assertSame(3, DB::table('tooth_status_codes')->count());
    }

    public function test_a_code_stays_unique_even_when_archived_and_never_changes(): void
    {
        $id = $this->insert();
        $this->refuses(fn () => DB::table('tooth_status_codes')->where('id', $id)->update(['code' => 'OTHER']), 'changing the code');
        $this->refuses(fn () => DB::table('tooth_status_codes')->where('id', $id)->update(['id' => 99]), 'changing the id');
        $this->refuses(fn () => DB::table('tooth_status_codes')->where('id', $id)->delete(), 'hard delete');
        $this->refuses(fn () => DB::table('tooth_status_codes')->insert(['id' => $id, 'code' => 'ANOTHER', 'english_name' => 'X']), 'replacing an id');

        DB::table('tooth_status_codes')->where('id', $id)->update(['deleted_at' => now()->format('Y-m-d H:i:s')]);
        $this->refuses(fn () => $this->insert(), 'reusing an archived code');
        DB::table('tooth_status_codes')->where('id', $id)->update(['english_name' => 'Renamed']);
        $this->assertSame('Renamed', DB::table('tooth_status_codes')->where('id', $id)->value('english_name'));
    }

    public function test_archived_rows_are_inactive_and_protected_codes_cannot_be_archived(): void
    {
        $active = $this->insert(['is_active' => 1]);
        $this->refuses(fn () => DB::table('tooth_status_codes')->where('id', $active)->update(['deleted_at' => now()->format('Y-m-d H:i:s')]), 'archiving an active code');
        DB::table('tooth_status_codes')->where('id', $active)->update(['is_active' => 0, 'deleted_at' => now()->format('Y-m-d H:i:s')]);
        $this->refuses(fn () => DB::table('tooth_status_codes')->where('id', $active)->update(['is_active' => 1]), 'activating an archived code');
        DB::table('tooth_status_codes')->where('id', $active)->update(['deleted_at' => null]);
        $this->assertNull(DB::table('tooth_status_codes')->where('id', $active)->value('deleted_at'));

        foreach (ToothStatusCode::PROTECTED_CODES as $code) {
            $id = $this->insert(['code' => $code, 'english_name' => ucfirst(strtolower($code))]);
            $this->refuses(fn () => DB::table('tooth_status_codes')->where('id', $id)->update(['deleted_at' => now()->format('Y-m-d H:i:s')]), "archiving protected $code");
            $this->refuses(fn () => $this->insert(['code' => $code, 'english_name' => 'Again', 'deleted_at' => now()->format('Y-m-d H:i:s')]), "second $code");
        }
    }

    public function test_seeder_adds_three_inactive_candidates_once_with_signed_audit(): void
    {
        $this->seed(ToothStatusCodeSeeder::class);
        $this->seed(ToothStatusCodeSeeder::class);

        $this->assertSame(['PRESENT' => 'Present', 'MISSING' => 'Missing', 'IMPACTED' => 'Impacted'],
            ToothStatusCode::orderBy('id')->pluck('english_name', 'code')->all());
        $this->assertSame(0, ToothStatusCode::where('is_active', true)->count());
        $this->assertSame(3, AuditLog::where('action', 'tooth_status_code.created')->count());
        $this->assertSame(['console'], AuditLog::where('action', 'tooth_status_code.created')->pluck('source')->unique()->values()->all());
        $this->assertSame([], config('tooth-status-codes.reviewed_labels'));
    }

    public function test_seeder_never_overwrites_or_recreates_existing_or_archived_rows(): void
    {
        DB::table('tooth_status_codes')->insert(['code' => 'PRESENT', 'english_name' => 'Edited name', 'is_active' => 0]);
        $this->seed(ToothStatusCodeSeeder::class);
        $this->assertSame('Edited name', ToothStatusCode::where('code', 'PRESENT')->value('english_name'));
        $this->assertSame(3, ToothStatusCode::count());
        $this->assertSame(2, AuditLog::where('action', 'tooth_status_code.created')->count());
    }

    public function test_seeder_rolls_back_when_audit_storage_fails_and_runs_with_the_demo_data(): void
    {
        DB::unprepared("CREATE TRIGGER fail_tooth_status_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'tooth_status_code.created' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->seed(ToothStatusCodeSeeder::class);
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertSame(0, ToothStatusCode::count());
        }
        DB::unprepared('DROP TRIGGER fail_tooth_status_audit');

        $this->assertContains(ToothStatusCodeSeeder::class, $this->demoSeeders());
    }

    /** @return list<string> */
    private function demoSeeders(): array
    {
        $source = file_get_contents((new \ReflectionClass(DemoDataSeeder::class))->getFileName());
        preg_match_all('/(\w+)::class,/', $source, $matches);

        return array_map(fn (string $name) => str_ends_with($name, 'ToothStatusCodeSeeder') ? ToothStatusCodeSeeder::class : $name, $matches[1]);
    }
}
