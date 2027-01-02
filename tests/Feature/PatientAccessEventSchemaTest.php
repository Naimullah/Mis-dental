<?php

namespace Tests\Feature;

use App\Models\Users\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\BypassesBranchLifecycle;
use Tests\TestCase;

final class PatientAccessEventSchemaTest extends TestCase
{
    use BypassesBranchLifecycle;
    use RefreshDatabase;

    private const TABLE = 'patient_access_events';

    private const MIGRATION = '2026_12_08_050000_create_patient_access_events_table';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertEmpty(DB::connection()->getConfig('url'));
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
    }

    public function test_schema_has_only_approved_required_fields_foreign_keys_and_timeline_indexes(): void
    {
        $this->assertTrue(Schema::hasTable(self::TABLE));
        $columns = collect(DB::select('PRAGMA table_info(patient_access_events)'));
        $fields = ['id', 'clinic_id', 'branch_id', 'patient_id', 'user_id', 'action', 'result', 'purpose', 'occurred_at'];
        $this->assertSame($fields, $columns->pluck('name')->all());
        $this->assertSame($fields, $columns->where('notnull', 1)->pluck('name')->values()->all());
        $this->assertSame(['id'], $columns->where('pk', 1)->pluck('name')->values()->all());
        $this->assertSame(
            ['INTEGER', 'INTEGER', 'INTEGER', 'INTEGER', 'INTEGER', 'VARCHAR(40)', 'VARCHAR(40)', 'VARCHAR(40)', 'TEXT'],
            $columns->pluck('type')->all(),
        );
        $this->assertStringContainsString('AUTOINCREMENT', DB::table('sqlite_schema')->where('name', self::TABLE)->value('sql'));
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);

        $foreignKeys = collect(DB::select('PRAGMA foreign_key_list(patient_access_events)'))->groupBy('id');
        $this->assertCount(4, $foreignKeys);
        $relationships = $foreignKeys->map(function ($group): string {
            $columns = $group->sortBy('seq')->values();
            foreach ($columns as $column) {
                $this->assertSame('RESTRICT', $column->on_update);
                $this->assertSame('RESTRICT', $column->on_delete);
            }

            return $columns->pluck('from')->implode(',').' => '.$columns->first()->table.'('.$columns->pluck('to')->implode(',').')';
        });
        $this->assertEqualsCanonicalizing([
            'clinic_id => clinics(id)', 'user_id => users(id)',
            'clinic_id,branch_id => clinic_branches(clinic_id,id)', 'clinic_id,patient_id => patients(clinic_id,id)',
        ], $relationships->all());

        $expectedIndexes = [
            'patient_access_events_patient_timeline_idx' => 'patient_id',
            'patient_access_events_branch_timeline_idx' => 'branch_id',
            'patient_access_events_actor_timeline_idx' => 'user_id',
        ];
        $indexes = collect(DB::select('PRAGMA index_list(patient_access_events)'))->keyBy('name');
        $this->assertEqualsCanonicalizing(array_keys($expectedIndexes), $indexes->keys()->all());
        foreach ($expectedIndexes as $index => $subject) {
            $this->assertSame(0, $indexes[$index]->unique);
            $this->assertSame(['clinic_id', $subject, 'occurred_at'], array_column(
                DB::select('SELECT name FROM pragma_index_info(?) ORDER BY seqno', [$index]), 'name',
            ));
            $plan = DB::select("EXPLAIN QUERY PLAN SELECT id FROM patient_access_events WHERE clinic_id = ? AND $subject = ? ORDER BY occurred_at DESC", [50, 1]);
            $this->assertStringContainsString($index, implode(' ', array_column($plan, 'detail')));
        }
    }

    public function test_identity_accepts_distinct_identical_events_and_required_fields_cannot_be_null(): void
    {
        $event = $this->fixture(50);
        $first = DB::table(self::TABLE)->insertGetId($event);
        $second = DB::table(self::TABLE)->insertGetId([...$event, 'id' => null]);
        $this->assertGreaterThan(0, $first);
        $this->assertGreaterThan($first, $second);
        $this->assertDatabaseHas(self::TABLE, ['id' => $first, ...$event]);
        $this->assertDatabaseHas(self::TABLE, ['id' => $second, ...$event]);
        foreach (array_keys($event) as $column) {
            $this->reject(fn () => DB::table(self::TABLE)->insert([...$event, $column => null]), "NOT NULL constraint failed: patient_access_events.$column");
        }
        $this->reject(fn () => DB::table(self::TABLE)->insert([...$event, 'id' => -1]), 'CHECK constraint failed');
        $this->assertDatabaseCount(self::TABLE, 2);
    }

    public function test_foreign_keys_reject_missing_and_cross_tenant_references_and_preserve_history(): void
    {
        $this->withoutBranchLifecycleGuard();
        $event = $this->fixture(50);
        $foreign = $this->fixture(51);
        $id = DB::table(self::TABLE)->insertGetId($event);
        foreach (['clinic_id', 'branch_id', 'patient_id', 'user_id'] as $column) {
            $this->reject(fn () => DB::table(self::TABLE)->insert([...$event, $column => 99999]), 'FOREIGN KEY constraint failed');
        }
        foreach (['branch_id', 'patient_id'] as $column) {
            $this->reject(fn () => DB::table(self::TABLE)->insert([...$event, $column => $foreign[$column]]), 'FOREIGN KEY constraint failed');
        }

        foreach (['clinics' => 'clinic_id', 'clinic_branches' => 'branch_id', 'patients' => 'patient_id', 'users' => 'user_id'] as $table => $column) {
            $parent = DB::table($table)->where('id', $event[$column]);
            $this->reject(fn () => $parent->delete());
            $this->reject(fn () => $parent->update(['id' => 99999]));
            $this->assertDatabaseHas($table, ['id' => $event[$column]]);
        }
        DB::table('users')->where('id', $event['user_id'])->update(['is_active' => false]);
        DB::table('patients')->where('id', $event['patient_id'])->update(['status' => 'inactive']);
        DB::table('clinic_branches')->where('id', $event['branch_id'])->update(['status' => 'suspended']);
        DB::table('clinics')->where('id', $event['clinic_id'])->update(['status' => 'suspended']);
        $this->assertDatabaseHas(self::TABLE, ['id' => $id, ...$event]);
        $this->assertDatabaseCount(self::TABLE, 1);
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_only_approved_action_purpose_pairs_results_and_canonical_utc_are_accepted(): void
    {
        $event = $this->fixture(50);
        $pairs = [
            'patient_viewed' => 'patient_record_view',
            'patient_editor_opened' => 'patient_record_edit',
            'patient_demographics_updated' => 'patient_demographics_update',
        ];
        foreach ($pairs as $action => $purpose) {
            foreach (['allowed', 'denied'] as $result) {
                $values = [...$event, 'action' => $action, 'purpose' => $purpose, 'result' => $result];
                $this->assertTrue(DB::table(self::TABLE)->insert($values));
                $this->assertDatabaseHas(self::TABLE, $values);
            }
            foreach (array_diff($pairs, [$purpose]) as $wrongPurpose) {
                $this->reject(fn () => DB::table(self::TABLE)->insert([...$event, 'action' => $action, 'purpose' => $wrongPurpose]), 'CHECK constraint failed');
            }
        }

        foreach (['action', 'result', 'purpose'] as $column) {
            foreach (['', 'unapproved', str_repeat('a', 41)] as $invalid) {
                $this->reject(fn () => DB::table(self::TABLE)->insert([...$event, $column => $invalid]), 'CHECK constraint failed');
            }
        }
        foreach ([
            '2024-02-29T12:34:56Z', '2024-02-29 12:34:56+00:00', '2024-02-29 12:34:56.000',
            '2023-02-29 12:34:56', '2024-02-30 12:34:56', '2024-02-29 24:00:00',
            '2024-02-29 12:34:60', '2024-02-29', 'not a time',
        ] as $invalidTime) {
            $this->reject(fn () => DB::table(self::TABLE)->insert([...$event, 'occurred_at' => $invalidTime]), 'CHECK constraint failed');
        }
        // SQLite refuses a relative time before the constraint can answer: a CHECK may not read the clock.
        foreach (['now', 'NOW'] as $clock) {
            $this->reject(fn () => DB::table(self::TABLE)->insert([...$event, 'occurred_at' => $clock]), 'non-deterministic use of strftime()', 'HY000');
        }
        $this->assertDatabaseCount(self::TABLE, 6);
    }

    public function test_sqlite_rejects_all_mutation_and_replacement_paths_with_recursive_triggers_on_or_off(): void
    {
        $event = $this->fixture(50);
        $id = DB::table(self::TABLE)->insertGetId($event);
        $row = DB::table(self::TABLE)->where('id', $id);
        $recursive = (int) DB::selectOne('PRAGMA recursive_triggers')->recursive_triggers;

        try {
            foreach ([0, 1] as $mode) {
                DB::statement("PRAGMA recursive_triggers = $mode");
                $this->assertSame($mode, (int) DB::selectOne('PRAGMA recursive_triggers')->recursive_triggers);
                $this->reject(fn () => DB::update("UPDATE patient_access_events SET result = 'denied' WHERE id = ?", [$id]), 'append-only');
                $this->reject(fn () => DB::delete('DELETE FROM patient_access_events WHERE id = ?', [$id]), 'append-only');
                $this->reject(fn () => $row->update(['result' => 'allowed']), 'append-only');
                $this->reject(fn () => $row->delete(), 'append-only');
                $values = [...$event, 'id' => $id, 'result' => 'denied'];
                $columns = implode(', ', array_keys($values));
                foreach (['REPLACE', 'INSERT OR REPLACE'] as $verb) {
                    $this->reject(fn () => DB::statement("$verb INTO patient_access_events ($columns) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)", array_values($values)), 'cannot be replaced');
                }
                $rowIdColumns = implode(', ', [...array_keys($event), 'rowid']);
                $this->reject(fn () => DB::statement("INSERT OR REPLACE INTO patient_access_events ($rowIdColumns) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)", array_values($values)), 'cannot be replaced');
                $this->reject(fn () => DB::table(self::TABLE)->upsert($values, ['id'], ['result']), 'cannot be replaced');
                $this->reject(fn () => DB::update("UPDATE OR REPLACE patient_access_events SET result = 'denied' WHERE id = ?", [$id]), 'append-only');
                $this->assertDatabaseHas(self::TABLE, ['id' => $id, ...$event]);
                $this->assertDatabaseCount(self::TABLE, 1);
            }
        } finally {
            DB::statement("PRAGMA recursive_triggers = $recursive");
        }
    }

    public function test_empty_rollback_and_replay_preserve_parents_and_populated_rollback_preserves_evidence(): void
    {
        $event = $this->fixture(50);
        $migration = require database_path('migrations/patients/'.self::MIGRATION.'.php');
        $parents = $this->schemaObjects(['clinics', 'clinic_branches', 'patients', 'users']);
        $before = $this->schemaObjects([self::TABLE]);
        $this->assertDatabaseHas('migrations', ['migration' => self::MIGRATION]);

        $migration->down();
        $this->assertFalse(Schema::hasTable(self::TABLE));
        $this->assertSame($parents, $this->schemaObjects(['clinics', 'clinic_branches', 'patients', 'users']));
        $migration->up();
        $this->assertSame($before, $this->schemaObjects([self::TABLE]));
        $this->assertSame($parents, $this->schemaObjects(['clinics', 'clinic_branches', 'patients', 'users']));
        $id = DB::table(self::TABLE)->insertGetId($event);
        $second = DB::table(self::TABLE)->insertGetId([...$event, 'result' => 'denied']);

        try {
            $migration->down();
            $this->fail('Expected populated migration rollback to be refused.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Cannot drop patient access events containing evidentiary records.', $exception->getMessage());
        }

        $this->assertSame($before, $this->schemaObjects([self::TABLE]));
        $this->assertSame($parents, $this->schemaObjects(['clinics', 'clinic_branches', 'patients', 'users']));
        $this->assertDatabaseHas(self::TABLE, ['id' => $id, ...$event]);
        $this->assertDatabaseHas(self::TABLE, ['id' => $second, ...$event, 'result' => 'denied']);
        $this->assertDatabaseCount(self::TABLE, 2);
        $this->reject(fn () => DB::table(self::TABLE)->delete(), 'append-only');
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    /** @return array<string, int|string> */
    private function fixture(int $clinicId): array
    {
        $this->ensureClinic($clinicId);
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinicId, 'code' => 'PAE', 'name' => 'Fixture branch']);
        $actor = User::factory()->create(['scope' => 'clinic']);
        $patient = DB::table('patients')->insertGetId([
            'clinic_id' => $clinicId, 'registered_at_branch_id' => $branch, 'patient_no' => 'PT-000001',
            'first_name' => 'Fixture', 'last_name' => 'Patient', 'birth_date_precision' => 'unknown',
            'created_by' => $actor->id, 'created_at' => '2024-01-01 00:00:00', 'updated_at' => '2024-01-01 00:00:00',
        ]);

        return [
            'clinic_id' => $clinicId, 'branch_id' => $branch, 'patient_id' => $patient, 'user_id' => $actor->id,
            'action' => 'patient_viewed', 'result' => 'allowed', 'purpose' => 'patient_record_view',
            'occurred_at' => '2024-02-29 12:34:56',
        ];
    }

    /**
     * @param  list<string>  $tables
     * @return list<array<string, mixed>>
     */
    private function schemaObjects(array $tables): array
    {
        return array_values(DB::table('sqlite_schema')->whereIn('tbl_name', $tables)->orderBy('type')->orderBy('name')
            ->get(['type', 'name', 'tbl_name', 'sql'])->map(fn (object $object) => (array) $object)->all());
    }

    /** Constraint and trigger refusals report SQLSTATE 23000; other refusals name their own. */
    private function reject(callable $write, ?string $reason = null, string $sqlState = '23000'): void
    {
        try {
            $write();
        } catch (QueryException $exception) {
            $this->assertSame($sqlState, (string) $exception->getCode(), $exception->getMessage());
            if ($reason !== null) {
                $this->assertStringContainsString($reason, $exception->getMessage());
            }

            return;
        }

        $this->fail('Expected SQLite to reject the operation.');
    }
}
