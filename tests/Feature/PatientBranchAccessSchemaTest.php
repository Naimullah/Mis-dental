<?php

namespace Tests\Feature;

use App\Models\Users\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use PDOException;
use RuntimeException;
use Tests\TestCase;

class PatientBranchAccessSchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertEmpty(DB::connection()->getConfig('url'));
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
        $this->assertSame(1, DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
    }

    public function test_exact_table_foreign_keys_and_indexes_are_applied_in_order(): void
    {
        $columns = collect(DB::select('PRAGMA table_info(patient_branch_access)'));
        $this->assertSame([
            'id', 'clinic_id', 'patient_id', 'branch_id', 'grant_basis', 'purpose', 'grant_status',
            'granted_by', 'granted_at', 'expires_at', 'revoked_by', 'revoked_at',
        ], $columns->pluck('name')->all());
        $this->assertSame(['id'], $columns->where('pk', 1)->pluck('name')->values()->all());
        $this->assertSame(['id', 'clinic_id', 'patient_id', 'branch_id', 'granted_by', 'revoked_by'], $columns->where('type', 'INTEGER')->pluck('name')->values()->all());
        $this->assertSame(['grant_basis', 'purpose', 'grant_status'], $columns->where('type', 'VARCHAR(40)')->pluck('name')->values()->all());
        $this->assertSame(['expires_at', 'revoked_by', 'revoked_at'], $columns->where('pk', 0)->where('notnull', 0)->pluck('name')->values()->all());
        $this->assertSame(['granted_at', 'expires_at', 'revoked_at'], $columns->where('type', 'TEXT')->pluck('name')->values()->all());
        $this->assertStringContainsString('AUTOINCREMENT', DB::table('sqlite_schema')->where('name', 'patient_branch_access')->value('sql'));

        $foreignKeys = collect(DB::select('PRAGMA foreign_key_list(patient_branch_access)'))->groupBy('id');
        $this->assertCount(5, $foreignKeys);
        $relationships = $foreignKeys->map(function ($key): string {
            $key = $key->sortBy('seq')->values();
            foreach ($key as $column) {
                $this->assertSame('RESTRICT', $column->on_update);
                $this->assertSame('RESTRICT', $column->on_delete);
            }

            return $key->pluck('from')->implode(',').' → '.$key[0]->table.'.'.$key->pluck('to')->implode(',');
        });
        $this->assertEqualsCanonicalizing([
            'clinic_id → clinics.id', 'clinic_id,patient_id → patients.clinic_id,id',
            'clinic_id,branch_id → clinic_branches.clinic_id,id', 'granted_by → users.id', 'revoked_by → users.id',
        ], $relationships->all());
        $this->assertSame(['clinic_id', 'id'], $this->indexColumns('patients_clinic_id_id_unique'));
        $this->assertSame(['clinic_id', 'patient_id', 'branch_id'], $this->indexColumns('patient_branch_access_active_unique'));
        $this->assertSame(['clinic_id', 'branch_id', 'grant_status', 'expires_at'], $this->indexColumns('patient_branch_access_branch_status_idx'));
        $this->assertSame(['clinic_id', 'patient_id', 'grant_status'], $this->indexColumns('patient_branch_access_patient_status_idx'));
        $this->assertSame(['granted_by'], $this->indexColumns('patient_branch_access_granted_by_idx'));
        $this->assertSame(['revoked_by'], $this->indexColumns('patient_branch_access_revoked_by_idx'));
        $indexes = collect(DB::select('PRAGMA index_list(patient_branch_access)'))->keyBy('name');
        $this->assertSame(1, $indexes['patient_branch_access_active_unique']->unique);
        $this->assertSame(1, $indexes['patient_branch_access_active_unique']->partial);
        $this->assertContains(['clinic_id', 'id'], $indexes->where('unique', 1)->where('partial', 0)->keys()->map($this->indexColumns(...))->all());
        $this->assertEqualsCanonicalizing([
            '2026_12_08_010000_add_patient_clinic_identity_index',
            '2026_12_08_020000_create_patient_branch_access_table',
        ], DB::table('migrations')->whereIn('migration', [
            '2026_12_08_010000_add_patient_clinic_identity_index',
            '2026_12_08_020000_create_patient_branch_access_table',
        ])->pluck('migration')->all());
        $this->assertLessThan(
            DB::table('migrations')->where('migration', '2026_12_08_020000_create_patient_branch_access_table')->value('id'),
            DB::table('migrations')->where('migration', '2026_12_08_010000_add_patient_clinic_identity_index')->value('id'),
        );
        $this->assertSame('ok', DB::selectOne('PRAGMA integrity_check')->integrity_check);
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_sqlite_rejects_invalid_grants_and_preserves_terminal_history(): void
    {
        $row = $this->fixture();
        $table = DB::table('patient_branch_access');
        foreach ([
            ['purpose' => 'referral'], ['grant_basis' => 'unknown'],
            ['expires_at' => null], ['expires_at' => Carbon::parse($row['granted_at'], 'UTC')->addDays(30)->addSecond()->toDateTimeString()],
            ['expires_at' => $row['granted_at']], ['granted_at' => '2020-01-01T00:00:00Z'],
            ['granted_at' => '2019-02-29 00:00:00'], ['grant_status' => 'revoked'],
            ['grant_status' => 'expired'], ['revoked_by' => $row['granted_by']],
            ['revoked_at' => $row['granted_at']], ['granted_by' => 999999],
        ] as $bad) {
            $this->reject(fn () => $table->insert(array_replace($row, $bad)));
        }

        $elapsed = [
            ...$row, 'grant_basis' => 'registration', 'purpose' => 'registration',
            'granted_at' => '2020-01-01 00:00:00', 'expires_at' => '2020-01-31 00:00:00',
        ];
        $this->reject(fn () => $table->insert([...$elapsed, 'grant_basis' => 'manual_approval', 'purpose' => 'care']));
        $id = $table->insertGetId($elapsed);
        $grant = DB::table('patient_branch_access')->where('id', $id);
        $this->reject(fn () => $table->insert($elapsed));
        $this->reject(fn () => $table->insertOrIgnore($elapsed));
        $this->reject(fn () => $grant->update(['purpose' => 'follow_up']));
        $this->reject(fn () => $grant->update(['grant_status' => 'revoked']));
        $this->reject(fn () => $grant->update([
            'grant_status' => 'revoked', 'revoked_by' => $row['granted_by'], 'revoked_at' => '2019-12-31 23:59:59',
        ]));
        $this->assertSame(1, $grant->update(['grant_status' => 'expired']));
        $this->reject(fn () => $grant->update(['grant_status' => 'active']));
        $this->reject(fn () => $grant->delete());
        $this->reject(fn () => DB::statement(
            "INSERT OR REPLACE INTO patient_branch_access SELECT id, clinic_id, patient_id, branch_id, grant_basis, purpose, 'active', granted_by, granted_at, expires_at, NULL, NULL FROM patient_branch_access WHERE id = ?",
            [$id],
        ));

        $future = [...$row, 'granted_at' => now('UTC')->subHour()->toDateTimeString(), 'expires_at' => now('UTC')->addHour()->toDateTimeString()];
        $next = $table->insertGetId($future);
        $replacement = DB::table('patient_branch_access')->where('id', $next);
        $this->reject(fn () => $replacement->update(['grant_status' => 'expired']));
        $this->assertSame(1, $replacement->update([
            'grant_status' => 'revoked', 'revoked_by' => $row['granted_by'], 'revoked_at' => now('UTC')->toDateTimeString(),
        ]));
        $this->reject(fn () => $replacement->update(['revoked_by' => null]));
        $this->assertNotSame($next, $table->insertGetId([...$row, 'grant_basis' => 'registration', 'purpose' => 'registration', 'expires_at' => null]));
        $this->assertDatabaseCount('patient_branch_access', 3);
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_cross_clinic_parents_and_rollback_are_guarded(): void
    {
        $parent = require database_path('migrations/patients/2026_12_08_010000_add_patient_clinic_identity_index.php');
        $child = require database_path('migrations/patients/2026_12_08_020000_create_patient_branch_access_table.php');
        try {
            $parent->down();
            $this->fail('The patient key was removed before the child table.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('before removing its parent index', $exception->getMessage());
        }
        $patientColumns = Schema::getColumnListing('patients');
        $child->down();
        $parent->down();
        $this->assertFalse(Schema::hasTable('patient_branch_access'));
        $this->assertSame([], $this->indexColumns('patients_clinic_id_id_unique'));
        $this->assertSame($patientColumns, Schema::getColumnListing('patients'));
        $parent->up();
        $child->up();

        $row = $this->fixture();
        $foreign = $this->fixture(51);
        $table = DB::table('patient_branch_access');
        $this->reject(fn () => $table->insert([...$row, 'patient_id' => $foreign['patient_id']]));
        $this->reject(fn () => $table->insert([...$row, 'branch_id' => $foreign['branch_id']]));
        $id = $table->insertGetId($row);
        $revoker = DB::table('users')->where('id', $foreign['granted_by']);
        DB::table('patient_branch_access')->where('id', $id)->update([
            'grant_status' => 'revoked', 'revoked_by' => $foreign['granted_by'], 'revoked_at' => now('UTC')->toDateTimeString(),
        ]);
        foreach ([
            DB::table('clinics')->where('id', $row['clinic_id']),
            DB::table('patients')->where('id', $row['patient_id']),
            DB::table('clinic_branches')->where('id', $row['branch_id']),
            DB::table('users')->where('id', $row['granted_by']),
            $revoker,
        ] as $parentRow) {
            $this->reject(fn () => $parentRow->update(['id' => 999999]));
            $this->reject(fn () => $parentRow->delete());
        }
        try {
            $child->down();
            $this->fail('A table with retained grants was dropped.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('grant history', $exception->getMessage());
        }
        $this->assertDatabaseCount('patient_branch_access', 1);
        $this->assertSame('ok', DB::selectOne('PRAGMA integrity_check')->integrity_check);
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_exactly_the_approved_basis_and_purpose_combinations_are_allowed(): void
    {
        $row = $this->fixture();
        $approved = [
            'registration' => ['registration'],
            'verified_visit' => ['care', 'follow_up'],
            'referral' => ['referral'],
            'manual_approval' => ['care', 'follow_up'],
        ];

        foreach ($approved as $basis => $permitted) {
            foreach (['registration', 'care', 'follow_up', 'referral'] as $purpose) {
                $values = [...$row, 'grant_basis' => $basis, 'purpose' => $purpose];
                if (! in_array($purpose, $permitted, true)) {
                    $this->reject(fn () => DB::table('patient_branch_access')->insert($values));

                    continue;
                }

                $id = DB::table('patient_branch_access')->insertGetId($values);
                $this->assertSame(1, DB::table('patient_branch_access')->where('id', $id)->update([
                    'grant_status' => 'revoked', 'revoked_by' => $row['granted_by'],
                    'revoked_at' => now('UTC')->toDateTimeString(),
                ]));
            }
        }
        $this->assertDatabaseCount('patient_branch_access', 6);
    }

    public function test_two_sqlite_connections_cannot_commit_a_duplicate_grant(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'patient-grant-');
        $this->assertNotFalse($file);
        $first = $second = null;
        try {
            $first = new PDO('sqlite:'.$file);
            $second = new PDO('sqlite:'.$file);
            foreach ([$first, $second] as $connection) {
                $connection->exec('PRAGMA foreign_keys=ON; PRAGMA busy_timeout=0');
            }
            unset($connection);
            $first->exec(<<<'SQL'
                CREATE TABLE clinics (id INTEGER PRIMARY KEY);
                CREATE TABLE patients (id INTEGER PRIMARY KEY, clinic_id INTEGER NOT NULL, UNIQUE(clinic_id, id));
                CREATE TABLE clinic_branches (id INTEGER PRIMARY KEY, clinic_id INTEGER NOT NULL, UNIQUE(clinic_id, id));
                CREATE TABLE users (id INTEGER PRIMARY KEY);
                INSERT INTO clinics VALUES (1);
                INSERT INTO patients VALUES (1, 1);
                INSERT INTO clinic_branches VALUES (1, 1);
                INSERT INTO users VALUES (1);
                SQL);
            foreach (DB::table('sqlite_schema')->where('tbl_name', 'patient_branch_access')->whereNotNull('sql')
                ->orderByRaw("CASE type WHEN 'table' THEN 0 WHEN 'index' THEN 1 ELSE 2 END")->pluck('sql') as $sql) {
                $first->exec($sql);
            }
            $insert = <<<'SQL'
                INSERT INTO patient_branch_access
                    (clinic_id,patient_id,branch_id,grant_basis,purpose,grant_status,granted_by,granted_at)
                VALUES (1,1,1,'registration','registration','active',1,CURRENT_TIMESTAMP)
                SQL;
            $first->exec('BEGIN IMMEDIATE');
            $first->exec($insert);
            try {
                $second->exec($insert);
                $this->fail('A second SQLite writer inserted while the first held the transaction.');
            } catch (PDOException $exception) {
                $this->assertSame(5, $exception->errorInfo[1]);
            }
            $first->exec('COMMIT');
            try {
                $second->exec($insert);
                $this->fail('The second writer inserted a duplicate after retry.');
            } catch (PDOException $exception) {
                $this->assertStringContainsString('duplicate patient branch grant', $exception->getMessage());
            }
            $this->assertSame(1, $second->query('SELECT COUNT(*) FROM patient_branch_access')->fetchColumn());
            $this->assertSame([], $second->query('PRAGMA foreign_key_check')->fetchAll());
        } finally {
            $first = $second = null;
            unlink($file);
        }
    }

    public function test_integrity_rejects_missing_fields_unknown_parents_and_invalid_domains(): void
    {
        $row = $this->fixture();
        $table = DB::table('patient_branch_access');
        foreach (array_keys($row) as $field) {
            $this->reject(fn () => $table->insert(array_diff_key($row, [$field => true])));
        }
        foreach (['clinic_id', 'patient_id', 'branch_id', 'granted_by'] as $field) {
            $this->reject(fn () => $table->insert([...$row, $field => 999999]), 'FOREIGN KEY constraint failed');
        }
        foreach (['grant_basis', 'purpose', 'grant_status'] as $field) {
            $this->reject(fn () => $table->insert([...$row, $field => str_repeat('x', 41)]));
        }
        $this->reject(fn () => $table->insert([...$row, 'expires_at' => str_replace(' ', 'T', $row['expires_at']).'+00:00']));

        $boundary = Carbon::parse($row['granted_at'], 'UTC')->addDays(30)->toDateTimeString();
        $id = $table->insertGetId([...$row, 'expires_at' => $boundary]);
        $transition = ['grant_status' => 'revoked', 'revoked_by' => $row['granted_by'], 'revoked_at' => $row['granted_at']];
        $grant = DB::table('patient_branch_access')->where('id', $id);
        $this->reject(fn () => $grant->update([...$transition, 'revoked_by' => 999999]), 'FOREIGN KEY constraint failed');
        $this->reject(fn () => $grant->update([...$transition, 'revoked_at' => $row['granted_at'].'.001']));
        $this->assertSame(1, $grant->update($transition));
        $this->assertDatabaseHas('patient_branch_access', ['id' => $id, 'expires_at' => $boundary, ...$transition]);
        $this->assertDatabaseCount('patient_branch_access', 1);
    }

    public function test_immutable_fields_and_failed_regrant_transaction_preserve_original_history(): void
    {
        $row = $this->fixture();
        $table = DB::table('patient_branch_access');
        $id = $table->insertGetId($row);
        $grant = DB::table('patient_branch_access')->where('id', $id);
        $original = (array) $grant->first();
        $transition = ['grant_status' => 'revoked', 'revoked_by' => $row['granted_by'], 'revoked_at' => $row['granted_at']];
        foreach ([
            'id' => $id + 1, 'clinic_id' => $row['clinic_id'] + 1,
            'patient_id' => $row['patient_id'] + 1, 'branch_id' => $row['branch_id'] + 1,
            'grant_basis' => 'verified_visit', 'purpose' => 'follow_up', 'granted_by' => $row['granted_by'] + 1,
            'granted_at' => '2020-01-01 00:00:00', 'expires_at' => $row['granted_at'],
        ] as $field => $value) {
            $this->reject(fn () => $grant->update([...$transition, $field => $value]), 'Invalid patient branch grant transition');
        }

        $this->reject(function () use ($grant, $table, $row, $transition): void {
            DB::transaction(function () use ($grant, $table, $row, $transition): void {
                $this->assertSame(1, $grant->update($transition));
                $table->insert([...$row, 'branch_id' => 999999]);
            });
        }, 'FOREIGN KEY constraint failed');
        $this->assertSame($original, (array) DB::table('patient_branch_access')->where('id', $id)->first());
        $this->assertDatabaseCount('patient_branch_access', 1);
        $this->assertSame('ok', DB::selectOne('PRAGMA integrity_check')->integrity_check);
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    private function fixture(int $clinicId = 50): array
    {
        $this->ensureClinic($clinicId);
        $branchId = DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinicId, 'code' => 'PBA', 'name' => 'Fixture branch']);
        $user = User::factory()->create(['scope' => 'clinic']);
        $patientId = DB::table('patients')->insertGetId([
            'clinic_id' => $clinicId, 'patient_no' => 'PT-000001', 'registered_at_branch_id' => $branchId,
            'first_name' => 'Fixture', 'last_name' => 'Patient', 'birth_date_precision' => 'unknown',
            'created_by' => $user->id, 'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2020-01-01 00:00:00',
        ]);

        return [
            'clinic_id' => $clinicId, 'patient_id' => $patientId, 'branch_id' => $branchId,
            'grant_basis' => 'manual_approval', 'purpose' => 'care', 'grant_status' => 'active',
            'granted_by' => $user->id, 'granted_at' => now('UTC')->subHour()->toDateTimeString(),
            'expires_at' => now('UTC')->addDay()->toDateTimeString(),
        ];
    }

    private function indexColumns(string $index): array
    {
        return array_column(DB::select('SELECT name FROM pragma_index_info(?) ORDER BY seqno', [$index]), 'name');
    }

    private function reject(callable $operation, ?string $reason = null): void
    {
        try {
            $operation();
            $this->fail('SQLite accepted a forbidden mutation.');
        } catch (QueryException $exception) {
            if ($reason !== null) {
                $this->assertStringContainsString($reason, $exception->getMessage());
            } else {
                $this->addToAssertionCount(1);
            }
        }
    }
}
