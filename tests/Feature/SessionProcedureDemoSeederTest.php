<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\ClinicServices\ClinicService;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\Diagnoses\Diagnosis;
use App\Models\TreatmentPlans\TreatmentPlan;
use App\Models\TreatmentPlans\TreatmentPlanItem;
use App\Models\Users\User;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\DiagnosisCodes\DiagnosisCodeSeeder;
use Database\Seeders\TreatmentPlans\DemoSessionProcedureSeeder;
use Database\Seeders\TreatmentPlans\DemoTreatmentSessionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SessionProcedureDemoSeederTest extends TestCase
{
    use BuildsExaminationFixtures;
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DiagnosisCodeSeeder::class);
        DB::table('currencies')->insertOrIgnore(['code' => 'AFN', 'english_name' => 'Afghani', 'symbol' => null, 'minor_units' => 2, 'is_active' => 1]);
    }

    private function callSeeders(): void
    {
        app()->call(DemoTreatmentSessionSeeder::class.'@run');
        app()->call(DemoSessionProcedureSeeder::class.'@run');
    }

    private function demoClinics(): void
    {
        foreach ([['DEMO-KABUL', 41], ['DEMO-HERAT', 42]] as [$code, $id]) {
            $this->fixture($id, true);
            DB::table('clinics')->where('id', $id)->update(['code' => $code]);
            foreach (['DEMO-SVC-1', 'DEMO-SVC-2', 'DEMO-SVC-3'] as $service) {
                ClinicService::factory()->create(['clinic_id' => $id, 'code' => $service]);
            }
        }
        $admin = User::factory()->create();
        $role = DB::table('roles')->where('code', 'platform_admin')->value('id')
            ?? DB::table('roles')->insertGetId(['code' => 'platform_admin', 'name' => 'Platform admin', 'scope' => 'platform', 'is_system' => true]);
        DB::table('user_roles')->insert(['user_id' => $admin->id, 'role_id' => $role, 'assigned_at' => now()]);
    }

    /** The demo plan with two accepted items (SVC-2 first, SVC-3 second), in progress. */
    private function demoPlan(int $clinic): int
    {
        $f = ['branch' => (int) DB::table('clinic_branches')->where('clinic_id', $clinic)->value('id'),
            'patient' => (int) DB::table('patients')->where(['clinic_id' => $clinic, 'patient_no' => 'PT-000001'])->value('id'),
            'dentist' => (int) DB::table('dentists')->where('clinic_id', $clinic)->value('id'), 'user' => (int) DB::table('users')->value('id')];
        $plan = TreatmentPlan::factory()->state(['clinic_id' => $clinic, 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'primary_dentist_id' => $f['dentist'],
            'plan_no' => 'TP-DEMO-I2', 'created_by' => $f['user']])->create();
        foreach ([[1, 'DEMO-SVC-2', '1500.00'], [2, 'DEMO-SVC-3', '800.50']] as [$priority, $code, $fee]) {
            $diagnosis = Diagnosis::factory()->state(['clinic_id' => $clinic, 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'dentist_id' => $f['dentist'],
                'diagnosis_code' => DB::table('diagnosis_codes')->orderBy('code')->value('code'), 'tooth_id' => DB::table('teeth')->orderBy('id')->offset($priority)->value('id'),
                'created_by' => $f['user']])->create();
            TreatmentPlanItem::factory()->state(['clinic_id' => $clinic, 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'plan_id' => $plan->id,
                'diagnosis_id' => $diagnosis->id, 'clinic_service_id' => DB::table('clinic_services')->where(['clinic_id' => $clinic, 'code' => $code])->value('id'),
                'estimated_fee' => $fee, 'currency_code' => 'AFN', 'priority' => $priority, 'created_by' => $f['user']])->create();
        }
        $version = ConsentTemplateVersion::factory()->forTemplate(ConsentTemplate::factory()->create(['clinic_id' => $clinic, 'consent_type' => 'GENERAL']))->create();
        $consent = DB::table('patient_consents')->insertGetId(['clinic_id' => $clinic, 'patient_id' => $f['patient'], 'template_version_id' => $version->id,
            'consent_status' => 'given', 'lawful_basis' => 'consent', 'captured_by' => $f['user'], 'given_at' => '2026-01-02 09:00:00',
            'signer_name' => 'Demo Signer', 'signer_relationship' => 'self', 'is_guardian' => 0, 'created_at' => '2026-01-02 09:00:00', 'updated_at' => '2026-01-02 09:00:00']);
        DB::table('treatment_plans')->where('id', $plan->id)->update(['status' => 'proposed', 'consent_id' => $consent, 'updated_at' => '2026-12-19 05:00:00']);
        foreach (['accepted', 'in_progress'] as $status) {
            DB::table('treatment_plans')->where('id', $plan->id)->update(['status' => $status, 'updated_at' => '2026-12-19 05:00:00']);
        }
        DB::table('treatment_plan_items')->where('plan_id', $plan->id)->update(['status' => 'accepted', 'updated_at' => '2026-12-19 05:00:00']);

        return (int) $plan->id;
    }

    public function test_nothing_is_made_without_demo_sessions(): void
    {
        $this->callSeeders();
        $this->assertSame(0, DB::table('session_procedures')->count());
    }

    public function test_seeder_is_idempotent_audited_without_notes_or_fees_and_standalone_without_a_plan(): void
    {
        $this->demoClinics();
        $this->callSeeders();
        $this->callSeeders();

        $this->assertSame(6, DB::table('session_procedures')->count());
        $this->assertEquals(['planned' => 1, 'performed' => 1, 'signed' => 1],
            DB::table('session_procedures')->where('clinic_id', 41)->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status')->all());
        $this->assertSame(0, DB::table('session_procedures')->whereNotNull('plan_item_id')->count());
        $this->assertSame(0, DB::table('session_procedures')->where('notes', 'not like', 'Demo procedure note%')->count());
        $this->assertSame(['in_progress'], DB::table('treatment_sessions')->whereIn('id', DB::table('session_procedures')->select('session_id'))->pluck('status')->unique()->values()->all());
        $this->assertEquals(['planned' => 6, 'performed' => 4, 'signed' => 2],
            DB::table('session_procedure_events')->selectRaw('to_status, count(*) n')->groupBy('to_status')->pluck('n', 'to_status')->all());

        $this->assertSame(8, DB::table('procedure_teeth')->count(), 'a pair, one tooth and one tooth in each of two clinics');
        $this->assertSame(['16', '24', '25', '26'], DB::table('procedure_teeth')->join('teeth', 'teeth.id', '=', 'procedure_teeth.tooth_id')->orderBy('tooth_code')->distinct()->pluck('tooth_code')->all());
        $this->assertSame(8, AuditLog::where('action', 'procedure_tooth.added')->count());
        $this->assertSame(6, AuditLog::where('action', 'session_procedure.created')->count());
        $this->assertSame(4, AuditLog::where('action', 'session_procedure.performed')->count());
        $this->assertSame(2, AuditLog::where('action', 'session_procedure.signed')->count());
        $this->assertSame(['console'], AuditLog::where('action', 'like', 'session_procedure.%')->pluck('source')->unique()->values()->all());
        $everything = json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()]);
        foreach (['Demo procedure', 'notes', 'fictional', 'actual_fee', '800.50'] as $secret) {
            $this->assertStringNotContainsString($secret, $everything);
        }
    }

    public function test_seeder_links_accepted_plan_items_when_the_service_and_currency_match(): void
    {
        $this->demoClinics();
        $plan = $this->demoPlan(42);
        $this->callSeeders();

        $linked = DB::table('session_procedures')->where('clinic_id', 42)->whereNotNull('plan_item_id')->get();
        $this->assertSame(2, $linked->count(), 'the planned and the performed one link; the signed one stands alone');
        foreach ($linked as $row) {
            $this->assertSame($plan, (int) DB::table('treatment_plan_items')->where('id', $row->plan_item_id)->value('plan_id'));
        }
        $this->assertSame(0, DB::table('session_procedures')->where('clinic_id', 41)->whereNotNull('plan_item_id')->count());
    }

    public function test_seeder_rolls_back_when_audit_storage_fails_and_is_in_the_demo_list(): void
    {
        $this->demoClinics();
        app()->call(DemoTreatmentSessionSeeder::class.'@run');
        DB::unprepared("CREATE TRIGGER fail_procedure_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'session_procedure.signed' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            app()->call(DemoSessionProcedureSeeder::class.'@run');
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertSame(0, DB::table('session_procedures')->count());
            $this->assertSame(0, DB::table('session_procedure_events')->count());
            $this->assertSame(0, DB::table('procedure_teeth')->count());
        }
        DB::unprepared('DROP TRIGGER fail_procedure_audit');

        $source = file_get_contents((new \ReflectionClass(DemoDataSeeder::class))->getFileName());
        $this->assertStringContainsString('DemoSessionProcedureSeeder::class,', $source);
    }
}
