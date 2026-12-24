<?php

namespace Tests\Feature;

use App\Enums\PatientCommunicationType;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientCommunicationMethod;
use Database\Seeders\SyntheticPatientSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class PatientCommunicationMethodSchemaTest extends TestCase
{
    use RefreshDatabase;

    private const TABLE = 'patient_communication_methods';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SyntheticPatientSeeder::class);
    }

    public function test_columns_empty_replay_and_populated_rollback_refusal(): void
    {
        $this->assertEqualsCanonicalizing([
            'id', 'clinic_id', 'patient_id', 'method_type', 'value', 'normalized_value', 'is_primary',
            'verified_at', 'created_at', 'updated_at', 'deleted_at',
        ], Schema::getColumnListing(self::TABLE));

        $migration = require database_path('migrations/patients/2026_12_12_000000_create_patient_communication_methods_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable(self::TABLE));
        $migration->up();
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));

        DB::table(self::TABLE)->insert($this->row());
        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_references_are_restrictive_and_tenant_safe(): void
    {
        foreach (DB::select('PRAGMA foreign_key_list(patient_communication_methods)') as $key) {
            $this->assertSame('RESTRICT', $key->on_update);
            $this->assertSame('RESTRICT', $key->on_delete);
        }

        // A patient of one clinic can never be linked under another clinic.
        $other = Patient::query()->where('clinic_id', '<>', $this->patient()->clinic_id)->firstOrFail();
        $this->reject(fn () => DB::table(self::TABLE)->insert($this->row(['patient_id' => $other->id])));
        $this->reject(fn () => DB::table(self::TABLE)->insert($this->row(['patient_id' => 999999])));
        $this->assertDatabaseCount(self::TABLE, 0);
    }

    public function test_domain_checks(): void
    {
        foreach ([
            ['method_type' => 'fax'], ['method_type' => null], ['value' => '   '], ['value' => str_repeat('a', 181)],
            ['normalized_value' => ''], ['is_primary' => 2], ['created_at' => null],
        ] as $fields) {
            $this->reject(fn () => DB::table(self::TABLE)->insert($this->row($fields)));
        }
        $this->assertDatabaseCount(self::TABLE, 0);
    }

    public function test_live_duplicates_and_second_primary_are_refused_but_shared_values_are_allowed(): void
    {
        $id = DB::table(self::TABLE)->insertGetId($this->row(['is_primary' => 1]));

        $this->reject(fn () => DB::table(self::TABLE)->insert($this->row()));
        $this->reject(fn () => DB::table(self::TABLE)->insert($this->row(['value' => 'b@example.invalid', 'normalized_value' => 'b@example.invalid', 'is_primary' => 1])));
        $this->reject(fn () => DB::table(self::TABLE)->insertOrIgnore($this->row()));
        $this->reject(fn () => DB::statement('INSERT OR REPLACE INTO patient_communication_methods (id, clinic_id, patient_id, method_type, value, normalized_value, created_at, updated_at) SELECT id, clinic_id, patient_id, method_type, value, normalized_value, created_at, updated_at FROM patient_communication_methods WHERE id = ?', [$id]));

        // Another type, another patient of the same clinic, and a removed row never block.
        DB::table(self::TABLE)->insert($this->row(['method_type' => 'phone', 'is_primary' => 1]));
        $sibling = Patient::query()->where('clinic_id', $this->patient()->clinic_id)->where('id', '<>', $this->patient()->id)->firstOrFail();
        DB::table(self::TABLE)->insert($this->row(['patient_id' => $sibling->id, 'is_primary' => 1]));
        DB::table(self::TABLE)->where('id', $id)->update(['deleted_at' => now()]);
        DB::table(self::TABLE)->insert($this->row(['is_primary' => 1]));

        // Restoring the removed row would conflict with its replacement.
        $this->reject(fn () => DB::table(self::TABLE)->where('id', $id)->update(['deleted_at' => null]));
        $this->assertDatabaseCount(self::TABLE, 4);
    }

    public function test_rows_keep_their_owner_and_cannot_be_erased(): void
    {
        $id = DB::table(self::TABLE)->insertGetId($this->row());
        $record = DB::table(self::TABLE)->where('id', $id);
        $sibling = Patient::query()->where('clinic_id', $this->patient()->clinic_id)->where('id', '<>', $this->patient()->id)->firstOrFail();

        $this->reject(fn () => $record->update(['patient_id' => $sibling->id]));
        $this->reject(fn () => $record->update(['clinic_id' => 999999]));
        $this->reject(fn () => $record->delete());
        $this->assertDatabaseCount(self::TABLE, 1);
    }

    public function test_deceased_patients_are_read_only(): void
    {
        $patient = $this->patient();
        $id = DB::table(self::TABLE)->insertGetId($this->row());
        // Built while this patient is still the first active one.
        $phone = $this->row(['method_type' => 'phone']);
        DB::table('patients')->where('id', $patient->id)->update(['status' => 'deceased']);

        $this->reject(fn () => DB::table(self::TABLE)->insert($phone));
        $this->reject(fn () => DB::table(self::TABLE)->where('id', $id)->update(['value' => 'c@example.invalid']));
        $this->reject(fn () => DB::table(self::TABLE)->where('id', $id)->update(['deleted_at' => now()]));
        $this->assertDatabaseHas(self::TABLE, ['id' => $id, 'deleted_at' => null]);
    }

    public function test_model_factory_casts_hidden_values_and_soft_delete(): void
    {
        $method = PatientCommunicationMethod::factory()->forPatient($this->patient())->create()->refresh();

        $this->assertSame(PatientCommunicationType::Email, $method->method_type);
        $this->assertFalse($method->is_primary);
        $this->assertNull($method->verified_at);
        $this->assertArrayNotHasKey('value', $method->toArray());
        $this->assertArrayNotHasKey('normalized_value', $method->toArray());
        $this->assertTrue($method->patient->is($this->patient()));
        $this->assertFalse($method->isFillable('clinic_id'));

        $method->delete();
        $this->assertSoftDeleted($method);
    }

    private function patient(): Patient
    {
        return Patient::query()->where('status', 'active')->orderBy('id')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function row(array $overrides = []): array
    {
        $patient = $this->patient();

        return array_replace([
            'clinic_id' => $patient->clinic_id, 'patient_id' => $patient->id, 'method_type' => 'email',
            'value' => 'a@example.invalid', 'normalized_value' => 'a@example.invalid',
            'created_at' => now(), 'updated_at' => now(),
        ], $overrides);
    }

    private function reject(callable $write): void
    {
        try {
            $write();
            $this->fail('The database accepted a forbidden write.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
