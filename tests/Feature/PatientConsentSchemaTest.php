<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\Patients\Patient;
use App\Models\Patients\PatientConsent;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\ConsentTemplates\ConsentTemplateSeeder;
use Database\Seeders\ConsentTemplates\ConsentTemplateVersionSeeder;
use Database\Seeders\Patients\DemoPatientConsentSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class PatientConsentSchemaTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private ClinicBranch $branch;

    private Patient $patient;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();
        Clinic::factory()->create(['id' => 41, 'code' => 'DEMO-KABUL']);
        $this->actor = User::factory()->create(['scope' => 'clinic', 'email' => 'kabul.dentist@example.test']);
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 41, 'code' => 'MAIN', 'name' => 'Main']);
        $this->branch = ClinicBranch::findOrFail($branch);
        $this->patient = Patient::factory()->registeredAt($this->branch, $this->actor, 'PT-000001')
            ->create(['first_name' => 'Demo', 'last_name' => 'Patient One']);
    }

    private function version(): ConsentTemplateVersion
    {
        return ConsentTemplateVersion::factory()->forTemplate(ConsentTemplate::factory()->create(['clinic_id' => 41]))->create();
    }

    public function test_replay_indexes_and_protected_rollback(): void
    {
        $migration = require database_path('migrations/consents/2026_12_16_070000_create_patient_consents_table.php');
        // Treatment plans (076) reference patient consents and add a unique index on them, so they are rolled back around the replay.
        $plans = require glob(database_path('migrations/*/2026_12_20_100000_create_treatment_plans_table.php'))[0];
        $plans->down();
        $migration->down();
        $migration->up();
        $plans->up();
        foreach ([['clinic_id', 'patient_id'], ['clinic_id', 'template_version_id'], ['captured_by']] as $columns) {
            $this->assertTrue(Schema::hasIndex('patient_consents', $columns));
        }
        $this->assertTrue(Schema::hasIndex('patient_consents', ['clinic_id', 'id'], 'unique'));
        $draft = PatientConsent::factory()->forCapture($this->patient, $this->version(), $this->actor)->create();
        $this->assertTrue($draft->patient->is($this->patient));
        $this->assertTrue($draft->capturedBy()->firstOrFail()->is($this->actor));
        $this->assertSame(41, $draft->clinic->id);
        $this->reject(fn () => $draft->delete());
        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_cross_clinic_references_invalid_signers_and_timestamps_are_rejected(): void
    {
        $draft = PatientConsent::factory()->forCapture($this->patient, $this->version(), $this->actor)->raw();
        $other = ConsentTemplateVersion::factory()->forTemplate(ConsentTemplate::factory()->create())->create();
        $given = ['consent_status' => 'given', 'given_at' => '2026-02-01 10:00:00'];
        foreach ([
            ['template_version_id' => $other->id],
            ['clinic_id' => $other->clinic_id, 'template_version_id' => $other->id],
            ['captured_by' => 99999], ['signer_name' => ' '], ['signer_name' => str_repeat('S', 181)],
            ['signer_relationship' => null], ['signer_relationship' => str_repeat('G', 41)],
            ['is_guardian' => 2], ['lawful_basis' => ''], ['lawful_basis' => str_repeat('L', 41)],
            ['consent_status' => 'deleted'], ['consent_status' => 'given'], ['given_at' => '2026-01-02 10:00:00'],
            ['given_at' => '2026-02-30 10:00:00'] + $given, ['evidence_storage_key' => str_repeat('x', 501)] + $given,
            ['consent_status' => 'withdrawn', 'withdrawn_at' => '2026-01-01 00:00:00'] + $given,
        ] as $invalid) {
            $this->reject(fn () => DB::table('patient_consents')->insert($invalid + $draft));
        }
        $this->assertDatabaseCount('patient_consents', 0);
    }

    public function test_signed_consent_keeps_original_language_hash_and_signer_after_version_change(): void
    {
        $version = $this->version();
        $row = PatientConsent::factory()->forCapture($this->patient, $version, $this->actor)->create();
        $row->forceFill(['consent_status' => 'given', 'given_at' => '2026-02-01 10:00:00',
            'evidence_storage_key' => 'synthetic/private'])->save();
        $this->assertArrayNotHasKey('evidence_storage_key', $row->toArray());
        $this->assertStringNotContainsString('synthetic/private', $row->toJson());
        $end = now()->addYear()->toDateString();
        DB::table('consent_template_versions')->where('id', $version->id)->update(['effective_to' => $end]);
        $next = ConsentTemplateVersion::factory()->forTemplate($version->template)->create(['effective_from' => $end]);
        DB::table('locales')->insertOrIgnore(['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true]);
        $dari = ConsentTemplateVersion::factory()->forTemplate($version->template)->create(['locale_code' => 'fa-AF']);
        $query = DB::table('patient_consents')->where('id', $row->id);
        $withdraw = ['consent_status' => 'withdrawn', 'withdrawn_at' => '2026-02-02 10:00:00'];
        foreach ([['template_version_id' => $next->id], ['template_version_id' => $dari->id],
            ['signer_name' => 'Other'], ['is_guardian' => true],
            ['signer_relationship' => 'other'], ['lawful_basis' => 'other'], ['evidence_storage_key' => null],
            ['given_at' => '2026-02-01 11:00:00'], ['captured_by' => $next->created_by]] as $change) {
            $this->reject(fn () => $query->update($change + $withdraw));
        }
        $this->reject(fn () => DB::statement('INSERT OR REPLACE INTO patient_consents SELECT * FROM patient_consents'));
        $query->update($withdraw);
        $this->reject(fn () => $query->update(['consent_status' => 'given', 'withdrawn_at' => null]));
        $this->reject(fn () => $query->delete());
        $signed = $row->refresh()->templateVersion;
        $this->assertSame($version->id, $signed->id);
        $this->assertSame($version->locale_code, $signed->locale_code);
        $this->assertSame($version->text_hash, $signed->text_hash);
        $this->assertSame('withdrawn', $row->consent_status);
        $this->assertFalse($row->is_guardian);
    }

    public function test_void_keeps_the_original_record_and_cannot_be_reversed(): void
    {
        $row = PatientConsent::factory()->forCapture($this->patient, $this->version(), $this->actor)->create();
        $row->forceFill(['consent_status' => 'voided'])->save();
        $this->reject(fn () => $row->forceFill(['consent_status' => 'draft'])->save());
        $this->assertSame('voided', $row->refresh()->consent_status);
    }

    private function prepareDemo(): void
    {
        Storage::fake('local');
        Patient::factory()->registeredAt($this->branch, $this->actor, 'PT-000002')
            ->create(['first_name' => 'Demo', 'last_name' => 'Patient Two']);
        DB::table('user_branch_memberships')->insert(['clinic_id' => 41, 'branch_id' => $this->branch->id,
            'user_id' => $this->actor->id, 'status' => 'active', 'starts_at' => now()->subDay()]);
        $role = DB::table('roles')->insertGetId(['code' => 'platform_admin', 'name' => 'Test', 'scope' => 'platform', 'is_system' => true]);
        $admin = User::factory()->create();
        DB::table('user_roles')->insert(['user_id' => $admin->id, 'role_id' => $role, 'assigned_at' => now(), 'assigned_by' => $admin->id]);
        foreach ([ConsentTemplateSeeder::class, ConsentTemplateVersionSeeder::class] as $class) {
            app($class)->setContainer(app())(['clinicId' => 41]);
        }
    }

    public function test_demo_seed_is_repeatable_and_signed_without_evidence(): void
    {
        $this->prepareDemo();
        $this->seed(DemoPatientConsentSeeder::class);
        $this->seed(DemoPatientConsentSeeder::class);
        $rows = PatientConsent::forClinic(41)->get();
        $this->assertCount(5, $rows);
        $this->assertEqualsCanonicalizing(['draft', 'draft', 'given', 'given', 'withdrawn'], $rows->pluck('consent_status')->all());
        $this->assertCount(2, $rows->where('is_guardian', true));
        $this->assertTrue($rows->every(fn ($row) => $row->evidence_storage_key === null && $row->captured_by === $this->actor->id));
        $logs = AuditLog::where('entity_type', 'patient_consent')->get();
        $this->assertEqualsCanonicalizing($rows->modelKeys(), $logs->pluck('entity_id')->all());
        foreach ($logs as $log) {
            $this->assertSame(41, $log->clinic_id);
            $this->assertSame('console', $log->source);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_demo_seeder_refuses_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Demo patient consents require local or testing mode.');
        app(DemoPatientConsentSeeder::class)->run(app(AuditTrail::class));
    }

    public function test_changed_demo_wording_aborts_the_batch(): void
    {
        $this->prepareDemo();
        $template = ConsentTemplate::forClinic(41)->where('consent_code', 'ROOT_CANAL')->sole();
        Storage::disk('local')->put(ConsentTemplateVersion::storageKey(41, $template->id, 'en', 'V1'), 'Changed');
        try {
            $this->seed(DemoPatientConsentSeeder::class);
            $this->fail('Expected placeholder verification failure.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('verified synthetic', $error->getMessage());
        }
        $this->assertDatabaseCount('patient_consents', 0);
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'patient_consent']);
    }

    public function test_audit_failure_rolls_back_seed(): void
    {
        $this->prepareDemo();
        DB::unprepared("CREATE TRIGGER reject_consent_audit BEFORE INSERT ON audit_logs
            WHEN NEW.entity_type = 'patient_consent' AND (SELECT count(*) FROM patient_consents) = 2
            BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        $this->reject(fn () => $this->seed(DemoPatientConsentSeeder::class));
        $this->assertDatabaseCount('patient_consents', 0);
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'patient_consent']);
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
