<?php

namespace Tests\Feature;

use App\Enums\BirthDatePrecision;
use App\Enums\PatientStatus;
use App\Models\Patients\Patient;
use App\Models\Users\User;
use Database\Seeders\SyntheticPatientSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class PatientSchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
        $this->assertEmpty(DB::connection()->getConfig('url'));
    }

    public function test_schema_replays_without_changing_parent_tables(): void
    {
        $migration = require database_path('migrations/patients/2026_12_06_010000_create_patients_table.php');
        $patientKey = require database_path('migrations/patients/2026_12_08_010000_add_patient_clinic_identity_index.php');
        $branchAccess = require database_path('migrations/patients/2026_12_08_020000_create_patient_branch_access_table.php');
        $branchAccess->down();
        $patientKey->down();
        $migration->down();
        $this->assertFalse(Schema::hasTable('patients'));
        $migration->up();
        $this->assertEqualsCanonicalizing([
            'id', 'clinic_id', 'patient_no', 'registered_at_branch_id', 'first_name', 'last_name',
            'father_name', 'gender_code', 'birth_date', 'birth_date_precision', 'occupation', 'blood_group',
            'preferred_locale_code', 'status', 'created_by', 'updated_by', 'created_at', 'updated_at',
        ], Schema::getColumnListing('patients'));
        $patientKey->up();
        $branchAccess->up();
        $this->assertTrue(Schema::hasTable('genders'));
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_tenant_identity_lifecycle_and_retention_are_enforced(): void
    {
        $first = $this->fixture(50);
        $second = $this->fixture(51);
        $id = DB::table('patients')->insertGetId($first);
        DB::table('patients')->insert($second);
        $this->assertDatabaseCount('patients', 2);
        $this->assertDatabaseHas('patients', ['id' => $id, 'status' => 'active']);
        $record = DB::table('patients')->where('id', $id);

        $this->reject(fn () => DB::table('patients')->insert($first));
        $this->reject(fn () => DB::table('patients')->insert(array_replace($first, [
            'patient_no' => 'PT-000002', 'registered_at_branch_id' => $second['registered_at_branch_id'],
        ])));
        $this->reject(fn () => $record->update(['patient_no' => 'PT-000009']));
        $this->reject(fn () => $record->update(['registered_at_branch_id' => $second['registered_at_branch_id']]));
        $this->reject(fn () => $record->update(['status' => 'merged']));
        $record->update(['status' => 'inactive']);
        $record->update(['status' => 'active']);
        $record->update(['status' => 'deceased']);
        $this->reject(fn () => $record->update(['status' => 'active']));
        $this->reject(fn () => $record->delete());
        $this->reject(fn () => DB::table('patients')->insertOrIgnore($first));
        $this->assertDatabaseHas('patients', ['id' => $id, 'status' => 'deceased']);

        $migration = require database_path('migrations/patients/2026_12_06_010000_create_patients_table.php');
        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_constraints_validate_reference_and_precision_shapes(): void
    {
        $base = $this->fixture(50);
        foreach ([
            ['first_name' => null], ['created_at' => null], ['registered_at_branch_id' => null],
            ['first_name' => "\t "], ['last_name' => str_repeat('a', 181)],
            ['patient_no' => 'PT-000000'], ['gender_code' => 'missing'], ['created_by' => 9999],
            ['updated_by' => 9999],
            ['preferred_locale_code' => 'missing'], ['blood_group' => 'unknown'],
            ['status' => 'merged'], ['birth_date' => '2020-02-30', 'birth_date_precision' => 'exact'],
            ['birth_date' => '2020-02-02', 'birth_date_precision' => 'month'],
            ['birth_date' => '2020-02-01', 'birth_date_precision' => 'year'],
            ['birth_date' => '2020-01-01'],
        ] as $fields) {
            $this->reject(fn () => DB::table('patients')->insert(array_replace($base, $fields)));
        }
        DB::table('patients')->insert(array_replace($base, [
            'patient_no' => 'PT-1000000', 'birth_date' => '2020-02-01', 'birth_date_precision' => 'month', 'blood_group' => 'AB-',
        ]));
        $this->assertDatabaseCount('patients', 1);
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_all_parent_references_are_restrictive_and_branch_reference_is_composite(): void
    {
        $foreignKeys = collect(DB::select('PRAGMA foreign_key_list(patients)'));
        $this->assertCount(7, $foreignKeys);
        foreach ($foreignKeys as $foreignKey) {
            $this->assertSame('RESTRICT', $foreignKey->on_update);
            $this->assertSame('RESTRICT', $foreignKey->on_delete);
        }
        $branch = $foreignKeys->where('table', 'clinic_branches')->sortBy('seq')->values();
        $this->assertCount(2, $branch);
        $this->assertSame($branch[0]->id, $branch[1]->id);
        $this->assertSame(['clinic_id', 'registered_at_branch_id'], $branch->pluck('from')->all());
        $this->assertSame(['clinic_id', 'id'], $branch->pluck('to')->all());
    }

    public function test_sqlite_indexes_cover_branch_scope_and_clinic_patient_numbers(): void
    {
        $indexes = collect(DB::select('PRAGMA index_list(patients)'))->keyBy('name');
        foreach ([
            'patients_clinic_branch_idx' => ['clinic_id', 'registered_at_branch_id'],
            'patients_clinic_status_idx' => ['clinic_id', 'status'],
            'patients_locale_idx' => ['preferred_locale_code'],
            'patients_creator_idx' => ['created_by'],
            'patients_updater_idx' => ['updated_by'],
        ] as $index => $columns) {
            $this->assertTrue($indexes->has($index), "Missing SQLite index {$index}.");
            $this->assertSame($columns, array_column(DB::select('SELECT name FROM pragma_index_info(?) ORDER BY seqno', [$index]), 'name'));
        }

        $unique = $indexes->where('unique', 1)->keys()->map(
            fn (string $index): array => array_column(DB::select('SELECT name FROM pragma_index_info(?) ORDER BY seqno', [$index]), 'name'),
        )->all();
        $this->assertContains(['clinic_id', 'patient_no'], $unique);

        $branchPlan = DB::select('EXPLAIN QUERY PLAN SELECT id FROM patients WHERE clinic_id = ? AND registered_at_branch_id = ?', [50, 1]);
        $numberPlan = DB::select('EXPLAIN QUERY PLAN SELECT id FROM patients WHERE clinic_id = ? AND patient_no = ?', [50, 'PT-000001']);
        $this->assertStringContainsString('patients_clinic_branch_idx', implode(' ', array_column($branchPlan, 'detail')));
        $this->assertStringContainsString('(clinic_id=? AND patient_no=?)', implode(' ', array_column($numberPlan, 'detail')));
        $this->assertSame('ok', DB::selectOne('PRAGMA integrity_check')->integrity_check);
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_synthetic_fixtures_have_scoped_relations_and_hide_sensitive_values(): void
    {
        $this->seed(SyntheticPatientSeeder::class);
        $this->assertDatabaseCount('patients', 4);
        $this->assertSame(2, Patient::query()->where('patient_no', 'PT-000001')->count());
        $patient = Patient::query()->where('status', 'inactive')->firstOrFail();
        $this->assertSame(PatientStatus::Inactive, $patient->status);
        $this->assertSame(BirthDatePrecision::Year, $patient->birth_date_precision);
        $this->assertSame('2000-01-01', $patient->birth_date->format('Y-m-d'));
        $this->assertSame($patient->clinic->id, $patient->registrationBranch->clinic_id);
        $this->assertSame($patient->created_by, $patient->creator->id);
        $this->assertSame([], array_intersect(
            ['first_name', 'last_name', 'father_name', 'birth_date', 'birth_date_precision'],
            array_keys($patient->toArray()),
        ));
        $this->assertFalse($patient->isFillable('clinic_id'));
        $this->assertFalse($patient->isFillable('first_name'));
        $this->assertFalse($patient->isFillable('status'));
        $this->assertTrue(PatientStatus::Active->canMoveTo(PatientStatus::Inactive));
        $this->assertFalse(PatientStatus::Deceased->canMoveTo(PatientStatus::Active));
    }

    private function fixture(int $clinic): array
    {
        $this->ensureClinic($clinic);
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => 'TEST', 'name' => 'Test branch']);
        $actor = User::factory()->create();

        return [
            'clinic_id' => $clinic, 'registered_at_branch_id' => $branch, 'patient_no' => 'PT-000001',
            'first_name' => 'Synthetic', 'last_name' => 'Fixture', 'birth_date_precision' => 'unknown',
            'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
        ];
    }

    private function reject(callable $operation): void
    {
        try {
            $operation();
            $this->fail('An invalid patient database operation succeeded.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
