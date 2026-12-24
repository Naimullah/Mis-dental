<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\MedicalConditions\MedicalCondition;
use App\Services\Audit\AuditTrail;
use Database\Seeders\MedicalConditions\MedicalConditionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class MedicalConditionSchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
    }

    public function test_empty_replay_default_identity_and_populated_rollback_guard(): void
    {
        $migration = require database_path('migrations/medical-conditions/2026_12_16_000000_create_medical_conditions_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('medical_conditions'));
        $migration->up();
        $this->assertSame(['id', 'code', 'name', 'is_active', 'created_at', 'updated_at', 'deleted_at'],
            Schema::getColumnListing('medical_conditions'));
        DB::table('medical_conditions')->insert(['code' => str_repeat('A', 40), 'name' => str_repeat('X', 180)]);
        $first = MedicalCondition::sole();
        $this->assertTrue($first->is_active);
        $this->assertGreaterThan($first->getKey(), MedicalCondition::factory()->create()->getKey());
        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_invalid_values_and_duplicate_codes_are_rejected_by_sqlite(): void
    {
        $row = ['code' => 'TEST_01', 'name' => 'Example'];
        DB::table('medical_conditions')->insert($row);
        $this->reject(fn () => DB::table('medical_conditions')->insert($row));
        foreach ([
            ['code' => null], ['code' => ''], ['code' => 'lower'], ['code' => 'A B'],
            ['code' => str_repeat('B', 41)], ['code' => "TEST\0BAD"], ['name' => ''],
            ['name' => null], ['name' => " \t"], ['name' => str_repeat('Y', 181)],
            ['is_active' => 2], ['is_active' => null],
        ] as $invalid) {
            $this->reject(fn () => DB::table('medical_conditions')->insert(
                $invalid + ['code' => 'VALID_02', 'name' => 'Valid']
            ));
        }
        $this->assertDatabaseCount('medical_conditions', 1);
    }

    public function test_retained_identity_and_inactive_restore(): void
    {
        $condition = MedicalCondition::factory()->create();
        $row = DB::table('medical_conditions')->where('id', $condition->id);
        $this->reject(fn () => $row->update(['code' => 'NEW_CODE']));
        $this->reject(fn () => $row->update(['id' => 999]));
        $this->reject(fn () => $row->delete());
        $condition->delete();
        $this->assertSame(0, MedicalCondition::count());
        $this->assertSame(1, MedicalCondition::onlyTrashed()->count());
        $this->reject(fn () => MedicalCondition::factory()->create(['code' => $condition->code]));
        $this->reject(fn () => DB::statement("INSERT OR REPLACE INTO medical_conditions(id, code, name) VALUES (?, 'OTHER', 'Other')", [$condition->id]));
        $this->reject(fn () => $row->update(['deleted_at' => null, 'is_active' => true]));
        $condition->restore();
        $this->assertFalse(MedicalCondition::sole()->is_active);
    }

    public function test_seed_is_inactive_protected_repeatable_and_audited(): void
    {
        $this->seed(MedicalConditionSeeder::class);
        $this->assertEqualsCanonicalizing(['DIABETES', 'HYPERTENSION', 'ASTHMA', 'HEART_DISEASE'],
            MedicalCondition::pluck('code')->all());
        $this->assertSame(0, MedicalCondition::where('is_active', true)->count());
        $this->reject(fn () => MedicalCondition::where('code', 'ASTHMA')->delete());
        $first = MedicalCondition::firstOrFail();
        $first->update(['name' => 'Reviewed test label', 'is_active' => true]);
        $this->seed(MedicalConditionSeeder::class);
        $this->assertDatabaseCount('medical_conditions', 4);
        $this->assertTrue($first->refresh()->is_active);
        $this->assertSame('Reviewed test label', $first->name);
        $logs = AuditLog::where('action', 'medical_condition.created')->get();
        $this->assertCount(4, $logs);
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_seed_rolls_back_on_failed_audit(): void
    {
        DB::unprepared("CREATE TRIGGER fail_condition_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'medical_condition.created' AND (SELECT COUNT(*) FROM medical_conditions) = 2
            BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        $this->reject(fn () => app(MedicalConditionSeeder::class)->run(app(AuditTrail::class)));
        $this->assertDatabaseCount('medical_conditions', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'medical_condition.created']);
    }

    private function reject(callable $write): void
    {
        try {
            $write();
            $this->fail('Expected database constraint rejection.');
        } catch (QueryException $error) {
            $this->assertSame('23000', (string) $error->getCode());
        }
    }
}
