<?php

namespace Tests\Feature;

use App\Enums\PatientAllergySeverity;
use App\Enums\PatientAllergyStatus;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientAllergy;
use Database\Seeders\SyntheticPatientSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class PatientAllergySchemaTest extends TestCase
{
    use RefreshDatabase;

    private const TABLE = 'patient_allergies';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SyntheticPatientSeeder::class);
    }

    private function patient(): Patient
    {
        return Patient::query()->orderBy('id')->firstOrFail();
    }

    /** @param array<string, mixed> $override */
    private function row(array $override = []): array
    {
        $patient = $this->patient();

        return $override + [
            'clinic_id' => $patient->clinic_id, 'patient_id' => $patient->id,
            'substance_name' => 'Synthetic substance', 'reaction' => 'Synthetic reaction', 'severity' => 'mild',
            'created_at' => now()->toDateTimeString(), 'updated_at' => now()->toDateTimeString(),
        ];
    }

    public function test_columns_defaults_empty_replay_and_populated_rollback_refusal(): void
    {
        $this->assertEqualsCanonicalizing([
            'id', 'clinic_id', 'patient_id', 'substance_name', 'reaction', 'severity', 'status', 'reviewed_at',
            'created_at', 'updated_at', 'created_by', 'updated_by',
        ], Schema::getColumnListing(self::TABLE));

        $migration = require database_path('migrations/patients/2026_12_16_030000_create_patient_allergies_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable(self::TABLE));
        $migration->up();
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));

        $allergy = PatientAllergy::factory()->forPatient($this->patient())->create();
        $this->assertSame(PatientAllergyStatus::Active, $allergy->refresh()->status);
        $this->assertSame(PatientAllergySeverity::Mild, $allergy->severity);
        $this->assertNull($allergy->reviewed_at);
        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_references_are_restrictive_and_tenant_safe(): void
    {
        foreach (DB::select('PRAGMA foreign_key_list(patient_allergies)') as $key) {
            $this->assertSame('RESTRICT', $key->on_update);
            $this->assertSame('RESTRICT', $key->on_delete);
        }
        $other = Patient::query()->where('clinic_id', '<>', $this->patient()->clinic_id)->firstOrFail();
        $this->reject(fn () => DB::table(self::TABLE)->insert($this->row(['patient_id' => $other->id])));
        $this->reject(fn () => DB::table(self::TABLE)->insert($this->row(['patient_id' => 999999])));
        $this->reject(fn () => DB::table(self::TABLE)->insert($this->row(['clinic_id' => 999999])));
        $this->reject(fn () => DB::table(self::TABLE)->insert($this->row(['created_by' => 999999])));
        $this->assertDatabaseCount(self::TABLE, 0);

        $this->assertNotNull(collect(DB::select('PRAGMA index_list(patient_allergies)'))
            ->firstWhere('name', 'patient_allergies_tenant_unique'));
        $this->assertNotNull(collect(DB::select('PRAGMA index_list(patient_allergies)'))
            ->firstWhere('name', 'patient_allergies_patient_idx'));
    }

    public function test_domain_checks(): void
    {
        foreach ([
            ['substance_name' => null], ['substance_name' => ''], ['substance_name' => '   '],
            ['substance_name' => ' padded'], ['substance_name' => str_repeat('a', 181)], ['substance_name' => "A\0B"],
            ['reaction' => null], ['reaction' => ''], ['reaction' => 'padded '], ['reaction' => str_repeat('r', 161)],
            ['severity' => null], ['severity' => 'life_threatening'], ['severity' => 'MILD'],
            ['status' => null], ['status' => 'resolved'],
            ['created_at' => null], ['updated_at' => null],
        ] as $invalid) {
            $this->reject(fn () => DB::table(self::TABLE)->insert($this->row($invalid)));
        }
        $this->assertDatabaseCount(self::TABLE, 0);

        foreach (['mild', 'moderate', 'severe', 'unknown'] as $severity) {
            DB::table(self::TABLE)->insert($this->row([
                'severity' => $severity, 'substance_name' => str_repeat('س', 180), 'reaction' => str_repeat('ر', 160),
            ]));
        }
        $this->assertDatabaseCount(self::TABLE, 4);
    }

    public function test_identity_and_creation_facts_are_retained_and_rows_are_never_deleted(): void
    {
        $allergy = PatientAllergy::factory()->forPatient($this->patient())->create();
        $row = DB::table(self::TABLE)->where('id', $allergy->id);
        $other = Patient::query()->where('clinic_id', '<>', $this->patient()->clinic_id)->firstOrFail();

        $this->reject(fn () => $row->update(['id' => 999]));
        $this->reject(fn () => $row->update(['clinic_id' => $other->clinic_id]));
        $this->reject(fn () => $row->update(['patient_id' => $other->id]));
        $this->reject(fn () => $row->update(['created_at' => '2000-01-01 00:00:00']));
        $this->reject(fn () => $row->delete());
        $this->reject(fn () => DB::statement(
            'INSERT OR REPLACE INTO patient_allergies(id, clinic_id, patient_id, substance_name, reaction, severity, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$allergy->id, $allergy->clinic_id, $allergy->patient_id, 'X', 'Y', 'mild', now()->toDateTimeString(), now()->toDateTimeString()]));
        $this->reject(fn () => DB::table('patients')->where('id', $allergy->patient_id)->delete());
        $this->assertDatabaseCount(self::TABLE, 1);
    }

    public function test_status_moves_review_dates_and_the_terminal_state(): void
    {
        $allergy = PatientAllergy::factory()->forPatient($this->patient())->create();
        $row = DB::table(self::TABLE)->where('id', $allergy->id);

        $row->update(['status' => 'inactive']);
        $row->update(['status' => 'active', 'reviewed_at' => '2026-12-01 10:00:00']);
        $this->reject(fn () => $row->update(['reviewed_at' => null]));
        $this->reject(fn () => $row->update(['reviewed_at' => '2026-11-30 10:00:00']));
        $row->update(['reviewed_at' => '2026-12-02 10:00:00', 'reaction' => 'Updated reaction']);

        $row->update(['status' => 'entered_in_error']);
        foreach ([
            ['status' => 'active'], ['status' => 'inactive'], ['reaction' => 'Changed'],
            ['substance_name' => 'Changed'], ['severity' => 'severe'], ['reviewed_at' => '2026-12-03 10:00:00'],
        ] as $change) {
            $this->reject(fn () => $row->update($change));
        }
        $row->update(['updated_by' => null, 'updated_at' => now()->toDateTimeString()]);
        $this->assertSame('entered_in_error', PatientAllergy::findOrFail($allergy->id)->status->value);

        $this->assertTrue(PatientAllergyStatus::Active->canMoveTo(PatientAllergyStatus::Inactive));
        $this->assertTrue(PatientAllergyStatus::Inactive->canMoveTo(PatientAllergyStatus::Active));
        $this->assertTrue(PatientAllergyStatus::Inactive->canMoveTo(PatientAllergyStatus::EnteredInError));
        $this->assertFalse(PatientAllergyStatus::Active->canMoveTo(PatientAllergyStatus::Active));
        foreach (PatientAllergyStatus::cases() as $next) {
            $this->assertFalse(PatientAllergyStatus::EnteredInError->canMoveTo($next));
        }
    }

    public function test_merged_patients_cannot_receive_new_allergies_and_clinical_text_is_hidden(): void
    {
        $allergy = PatientAllergy::factory()->forPatient($this->patient())->create();
        $this->assertArrayNotHasKey('substance_name', $allergy->toArray());
        $this->assertArrayNotHasKey('reaction', $allergy->toArray());

        $patient = Patient::query()->where('id', '<>', $this->patient()->id)
            ->where('clinic_id', $this->patient()->clinic_id)->first();
        if ($patient === null) {
            $this->markTestSkipped('Needs a second patient in the clinic.');
        }
        DB::statement('DROP TRIGGER IF EXISTS patients_guard_update');
        DB::table('patients')->where('id', $patient->id)->update(['status' => 'merged']);
        $this->reject(fn () => DB::table(self::TABLE)->insert($this->row(['patient_id' => $patient->id])));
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
