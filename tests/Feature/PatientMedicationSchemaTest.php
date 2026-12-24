<?php

namespace Tests\Feature;

use App\Enums\PatientMedicationStatus;
use App\Models\Audit\AuditLog;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientMedication;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Patients\DemoPatientMedicationSeeder;
use Database\Seeders\SyntheticPatientSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class PatientMedicationSchemaTest extends TestCase
{
    use RefreshDatabase;

    private const TABLE = 'patient_medications';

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
            'medication_name' => 'Synthetic medication', 'dose_text' => 'Synthetic dose',
            'frequency_text' => 'Synthetic schedule', 'started_on' => '2026-01-05', 'status' => 'active',
            'recorded_by' => User::query()->value('id'),
            'created_at' => now()->toDateTimeString(), 'updated_at' => now()->toDateTimeString(),
        ];
    }

    public function test_columns_defaults_empty_replay_and_populated_rollback_refusal(): void
    {
        $this->assertEqualsCanonicalizing([
            'id', 'clinic_id', 'patient_id', 'medication_name', 'dose_text', 'frequency_text', 'started_on',
            'ended_on', 'status', 'recorded_by', 'created_at', 'updated_at', 'updated_by',
        ], Schema::getColumnListing(self::TABLE));

        $migration = require database_path('migrations/patients/2026_12_16_040000_create_patient_medications_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable(self::TABLE));
        $migration->up();
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));

        $medication = PatientMedication::factory()->forPatient($this->patient())->create();
        $this->assertSame(PatientMedicationStatus::Active, $medication->refresh()->status);
        $this->assertNull($medication->ended_on);
        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_references_are_restrictive_and_tenant_safe(): void
    {
        foreach (DB::select('PRAGMA foreign_key_list(patient_medications)') as $key) {
            $this->assertSame('RESTRICT', $key->on_update);
            $this->assertSame('RESTRICT', $key->on_delete);
        }
        $other = Patient::query()->where('clinic_id', '<>', $this->patient()->clinic_id)->firstOrFail();
        $this->reject(fn () => DB::table(self::TABLE)->insert($this->row(['patient_id' => $other->id])));
        $this->reject(fn () => DB::table(self::TABLE)->insert($this->row(['patient_id' => 999999])));
        $this->reject(fn () => DB::table(self::TABLE)->insert($this->row(['clinic_id' => 999999])));
        $this->reject(fn () => DB::table(self::TABLE)->insert($this->row(['recorded_by' => 999999])));
        $this->reject(fn () => DB::table(self::TABLE)->insert($this->row(['recorded_by' => null])));
        $this->reject(fn () => DB::table(self::TABLE)->insert($this->row(['updated_by' => 999999])));
        $this->assertDatabaseCount(self::TABLE, 0);

        $indexed = collect(DB::select('PRAGMA index_list(patient_medications)'))->pluck('name');
        $this->assertTrue($indexed->contains('patient_medications_patient_idx'));
        $this->assertTrue($indexed->contains('patient_medications_recorder_idx'));
    }

    public function test_domain_and_date_checks(): void
    {
        foreach ([
            ['medication_name' => null], ['medication_name' => ''], ['medication_name' => '  '], ['medication_name' => ' x'],
            ['medication_name' => str_repeat('a', 181)], ['medication_name' => "A\0B"],
            ['dose_text' => null], ['dose_text' => ''], ['dose_text' => 'x '], ['dose_text' => str_repeat('d', 501)],
            ['frequency_text' => null], ['frequency_text' => ''], ['frequency_text' => str_repeat('f', 501)],
            ['started_on' => null], ['started_on' => '2026-13-01'], ['started_on' => '05/01/2026'], ['started_on' => '2026-02-30'],
            ['status' => null], ['status' => 'resolved'], ['status' => 'ACTIVE'],
            ['ended_on' => '2026-01-04'], ['ended_on' => 'tomorrow'],
            ['status' => 'active', 'ended_on' => '2026-02-01'],
            ['status' => 'stopped', 'ended_on' => null],
            ['created_at' => null], ['updated_at' => null],
        ] as $invalid) {
            $this->reject(fn () => DB::table(self::TABLE)->insert($this->row($invalid)));
        }
        $this->assertDatabaseCount(self::TABLE, 0);

        DB::table(self::TABLE)->insert($this->row(['medication_name' => str_repeat('س', 180), 'dose_text' => str_repeat('د', 500)]));
        DB::table(self::TABLE)->insert($this->row(['status' => 'stopped', 'ended_on' => '2026-01-05']));
        DB::table(self::TABLE)->insert($this->row(['status' => 'entered_in_error', 'ended_on' => null, 'started_on' => '2030-01-01']));
        $this->assertDatabaseCount(self::TABLE, 3);
    }

    public function test_identity_name_and_creation_facts_are_retained_and_rows_are_never_deleted(): void
    {
        $medication = PatientMedication::factory()->forPatient($this->patient())->create();
        $row = DB::table(self::TABLE)->where('id', $medication->id);
        $other = Patient::query()->where('clinic_id', '<>', $this->patient()->clinic_id)->firstOrFail();
        $someone = User::factory()->create();

        $this->reject(fn () => $row->update(['id' => 999]));
        $this->reject(fn () => $row->update(['clinic_id' => $other->clinic_id]));
        $this->reject(fn () => $row->update(['patient_id' => $other->id]));
        $this->reject(fn () => $row->update(['recorded_by' => $someone->id]));
        $this->reject(fn () => $row->update(['created_at' => '2000-01-01 00:00:00']));
        $this->reject(fn () => $row->update(['medication_name' => 'Renamed']));
        $this->reject(fn () => $row->delete());
        $this->reject(fn () => DB::statement(
            'INSERT OR REPLACE INTO patient_medications(id, clinic_id, patient_id, medication_name, dose_text, frequency_text, started_on, status, recorded_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$medication->id, $medication->clinic_id, $medication->patient_id, 'X', 'Y', 'Z', '2026-01-05', 'active', $medication->recorded_by, now()->toDateTimeString(), now()->toDateTimeString()]));
        $this->reject(fn () => DB::table('patients')->where('id', $medication->patient_id)->delete());
        $this->reject(fn () => DB::table('users')->where('id', $medication->recorded_by)->delete());

        $row->update(['dose_text' => 'Corrected dose', 'updated_by' => $someone->id, 'updated_at' => now()->toDateTimeString()]);
        $this->assertSame('Corrected dose', PatientMedication::find($medication->id)->makeVisible('dose_text')->dose_text);
        $this->assertDatabaseCount(self::TABLE, 1);
    }

    public function test_status_moves_end_dates_and_the_terminal_state(): void
    {
        $medication = PatientMedication::factory()->forPatient($this->patient())->create();
        $row = DB::table(self::TABLE)->where('id', $medication->id);

        $this->reject(fn () => $row->update(['status' => 'stopped']));
        $row->update(['status' => 'stopped', 'ended_on' => '2026-03-01']);
        $this->reject(fn () => $row->update(['status' => 'active']));
        $row->update(['status' => 'active', 'ended_on' => null]);
        $row->update(['status' => 'entered_in_error']);
        foreach ([
            ['status' => 'active'], ['status' => 'stopped', 'ended_on' => '2026-03-01'], ['dose_text' => 'Changed'],
            ['frequency_text' => 'Changed'], ['started_on' => '2026-01-06'], ['ended_on' => '2026-03-01'],
        ] as $change) {
            $this->reject(fn () => $row->update($change));
        }
        $row->update(['updated_by' => null, 'updated_at' => now()->toDateTimeString()]);

        $this->assertTrue(PatientMedicationStatus::Active->canMoveTo(PatientMedicationStatus::Stopped));
        $this->assertTrue(PatientMedicationStatus::Stopped->canMoveTo(PatientMedicationStatus::Active));
        $this->assertTrue(PatientMedicationStatus::Stopped->canMoveTo(PatientMedicationStatus::EnteredInError));
        $this->assertFalse(PatientMedicationStatus::Active->canMoveTo(PatientMedicationStatus::Active));
        foreach (PatientMedicationStatus::cases() as $next) {
            $this->assertFalse(PatientMedicationStatus::EnteredInError->canMoveTo($next));
        }
    }

    public function test_merged_patients_cannot_receive_medications_and_clinical_text_is_hidden(): void
    {
        $medication = PatientMedication::factory()->forPatient($this->patient())->stopped()->create();
        foreach (['medication_name', 'dose_text', 'frequency_text'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $medication->toArray());
        }
        $this->assertSame('2026-02-10', $medication->refresh()->ended_on->format('Y-m-d'));

        $patient = Patient::query()->where('id', '<>', $this->patient()->id)
            ->where('clinic_id', $this->patient()->clinic_id)->firstOrFail();
        DB::statement('DROP TRIGGER IF EXISTS patients_guard_update');
        DB::table('patients')->where('id', $patient->id)->update(['status' => 'merged']);
        $this->reject(fn () => DB::table(self::TABLE)->insert($this->row(['patient_id' => $patient->id])));
    }

    public function test_demo_seeder_is_local_only_idempotent_audited_and_leaves_clinical_text_out_of_the_audit(): void
    {
        $admin = User::factory()->create();
        $role = DB::table('roles')->insertGetId(['code' => 'platform_admin', 'name' => 'Platform admin', 'scope' => 'platform', 'is_system' => true]);
        DB::table('user_roles')->insert(['user_id' => $admin->id, 'role_id' => $role, 'assigned_at' => now(), 'assigned_by' => $admin->id]);
        DB::statement('DROP TRIGGER IF EXISTS patients_guard_update');
        foreach (DB::table('clinics')->orderBy('id')->pluck('id')->values() as $index => $clinicId) {
            DB::table('clinics')->where('id', $clinicId)->update(['code' => ['DEMO-KABUL', 'DEMO-HERAT'][$index]]);
        }
        DB::table('patients')->update(['first_name' => 'Demo']);
        $active = DB::table('patients')->where('status', 'active')->count();

        $this->seed(DemoPatientMedicationSeeder::class);
        $this->assertDatabaseCount(self::TABLE, $active * 2);
        $this->assertSame($active, PatientMedication::where('status', 'active')->count());
        $this->assertSame($active, PatientMedication::where('status', 'stopped')->whereNotNull('ended_on')->count());
        $this->seed(DemoPatientMedicationSeeder::class);
        $this->assertDatabaseCount(self::TABLE, $active * 2);

        $logs = AuditLog::where('action', 'patient_medication.created')->get();
        $this->assertCount($active * 2, $logs);
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $text = json_encode(DB::table('audit_logs')->get()).json_encode(DB::table('audit_log_changes')->get());
        $this->assertStringNotContainsString('Demo medication', $text);
    }

    public function test_demo_seeder_rolls_back_when_the_audit_fails_and_refuses_production(): void
    {
        $admin = User::factory()->create();
        $role = DB::table('roles')->insertGetId(['code' => 'platform_admin', 'name' => 'Platform admin', 'scope' => 'platform', 'is_system' => true]);
        DB::table('user_roles')->insert(['user_id' => $admin->id, 'role_id' => $role, 'assigned_at' => now(), 'assigned_by' => $admin->id]);
        DB::statement('DROP TRIGGER IF EXISTS patients_guard_update');
        DB::table('clinics')->orderBy('id')->limit(1)->update(['code' => 'DEMO-KABUL']);
        DB::table('patients')->update(['first_name' => 'Demo']);
        DB::unprepared("CREATE TRIGGER fail_medication_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'patient_medication.created' AND (SELECT COUNT(*) FROM patient_medications) = 2
            BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        $this->reject(fn () => app(DemoPatientMedicationSeeder::class)->run(app(AuditTrail::class)));
        $this->assertDatabaseCount(self::TABLE, 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'patient_medication.created']);

        $this->app['env'] = 'production';
        $this->expectException(RuntimeException::class);
        app(DemoPatientMedicationSeeder::class)->run(app(AuditTrail::class));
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
