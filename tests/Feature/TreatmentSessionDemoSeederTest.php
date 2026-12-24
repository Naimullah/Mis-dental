<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\TreatmentPlans\TreatmentPlan;
use App\Models\Users\User;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\TreatmentPlans\DemoTreatmentSessionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TreatmentSessionDemoSeederTest extends TestCase
{
    use BuildsExaminationFixtures;
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    private function callSeeder(): void
    {
        app()->call(DemoTreatmentSessionSeeder::class.'@run');
    }

    private function demoClinics(): void
    {
        foreach ([['DEMO-KABUL', 41], ['DEMO-HERAT', 42]] as [$code, $id]) {
            $this->fixture($id, true);
            DB::table('clinics')->where('id', $id)->update(['code' => $code]);
        }
        $admin = User::factory()->create();
        $role = DB::table('roles')->where('code', 'platform_admin')->value('id')
            ?? DB::table('roles')->insertGetId(['code' => 'platform_admin', 'name' => 'Platform admin', 'scope' => 'platform', 'is_system' => true]);
        DB::table('user_roles')->insert(['user_id' => $admin->id, 'role_id' => $role, 'assigned_at' => now()]);
    }

    private function demoPlan(int $clinic, bool $running): int
    {
        $f = ['branch' => (int) DB::table('clinic_branches')->where('clinic_id', $clinic)->value('id'),
            'patient' => (int) DB::table('patients')->where(['clinic_id' => $clinic, 'patient_no' => 'PT-000001'])->value('id'),
            'dentist' => (int) DB::table('dentists')->where('clinic_id', $clinic)->value('id'), 'user' => (int) DB::table('users')->value('id')];
        $plan = TreatmentPlan::factory()->state(['clinic_id' => $clinic, 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'primary_dentist_id' => $f['dentist'],
            'plan_no' => 'TP-DEMO-I2', 'created_by' => $f['user']])->create();
        if ($running) {
            $version = ConsentTemplateVersion::factory()->forTemplate(ConsentTemplate::factory()->create(['clinic_id' => $clinic, 'consent_type' => 'GENERAL']))->create();
            $consent = DB::table('patient_consents')->insertGetId(['clinic_id' => $clinic, 'patient_id' => $f['patient'], 'template_version_id' => $version->id,
                'consent_status' => 'given', 'lawful_basis' => 'consent', 'captured_by' => $f['user'], 'given_at' => '2026-01-02 09:00:00',
                'signer_name' => 'Demo Signer', 'signer_relationship' => 'self', 'is_guardian' => 0, 'created_at' => '2026-01-02 09:00:00', 'updated_at' => '2026-01-02 09:00:00']);
            DB::table('treatment_plans')->where('id', $plan->id)->update(['status' => 'proposed', 'consent_id' => $consent, 'updated_at' => '2026-12-19 05:00:00']);
            foreach (['accepted', 'in_progress'] as $status) {
                DB::table('treatment_plans')->where('id', $plan->id)->update(['status' => $status, 'updated_at' => '2026-12-19 05:00:00']);
            }
        }

        return (int) $plan->id;
    }

    public function test_nothing_is_made_without_demo_clinics(): void
    {
        $this->callSeeder();
        $this->assertSame(0, DB::table('treatment_sessions')->count());
    }

    public function test_seeder_is_idempotent_audited_without_notes_and_links_the_plan_only_when_in_progress(): void
    {
        $this->demoClinics();
        $this->callSeeder();
        $this->callSeeder();

        $this->assertSame(6, DB::table('treatment_sessions')->count());
        $this->assertEquals(['in_progress' => 1, 'planned' => 1, 'signed' => 1],
            DB::table('treatment_sessions')->where('clinic_id', 41)->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status')->all());
        $this->assertSame(0, DB::table('treatment_sessions')->whereNotNull('plan_id')->count());
        $this->assertSame(0, DB::table('treatment_sessions')->whereNotNull('appointment_id')->count());
        $this->assertSame(0, DB::table('treatment_sessions')->where('clinical_notes', 'not like', 'Demo session note%')->count());
        $this->assertEquals(['planned' => 6, 'in_progress' => 4, 'completed' => 2, 'signed' => 2],
            DB::table('treatment_session_events')->selectRaw('to_status, count(*) n')->groupBy('to_status')->pluck('n', 'to_status')->all());

        $this->assertSame(6, AuditLog::where('action', 'treatment_session.created')->count());
        $this->assertSame(4, AuditLog::where('action', 'treatment_session.started')->count());
        $this->assertSame(2, AuditLog::where('action', 'treatment_session.completed')->count());
        $this->assertSame(2, AuditLog::where('action', 'treatment_session.signed')->count());
        $this->assertSame(['console'], AuditLog::where('action', 'like', 'treatment_session.%')->pluck('source')->unique()->values()->all());
        $everything = json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()]);
        foreach (['Demo session', 'clinical_notes', 'fictional'] as $secret) {
            $this->assertStringNotContainsString($secret, $everything);
        }
    }

    public function test_seeder_links_the_demo_plan_only_when_it_is_in_progress(): void
    {
        $this->demoClinics();
        $draft = $this->demoPlan(41, false);
        $running = $this->demoPlan(42, true);
        $this->callSeeder();

        $this->assertSame(0, DB::table('treatment_sessions')->where('clinic_id', 41)->whereNotNull('plan_id')->count(), 'a draft plan is not linked');
        $this->assertSame(3, DB::table('treatment_sessions')->where(['clinic_id' => 42, 'plan_id' => $running])->count());
        $this->assertSame(0, DB::table('treatment_sessions')->where('plan_id', $draft)->count());
    }

    public function test_seeder_rolls_back_when_audit_storage_fails_and_is_in_the_demo_list(): void
    {
        $this->demoClinics();
        DB::unprepared("CREATE TRIGGER fail_session_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'treatment_session.signed' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->callSeeder();
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertSame(0, DB::table('treatment_sessions')->count());
            $this->assertSame(0, DB::table('treatment_session_events')->count());
        }
        DB::unprepared('DROP TRIGGER fail_session_audit');

        $source = file_get_contents((new \ReflectionClass(DemoDataSeeder::class))->getFileName());
        $this->assertStringContainsString('DemoTreatmentSessionSeeder::class,', $source);
    }
}
