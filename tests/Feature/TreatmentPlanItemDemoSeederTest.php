<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\Diagnoses\Diagnosis;
use App\Models\Users\User;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\DiagnosisCodes\DiagnosisCodeSeeder;
use Database\Seeders\TreatmentPlans\DemoTreatmentPlanItemSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TreatmentPlanItemDemoSeederTest extends TestCase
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
        app()->call(DemoTreatmentPlanItemSeeder::class.'@run');
    }

    private function demoClinics(bool $diagnoses = true): void
    {
        $this->seed(DiagnosisCodeSeeder::class);
        DB::table('currencies')->insertOrIgnore(['code' => 'AFN', 'english_name' => 'Afghani', 'symbol' => null, 'minor_units' => 2, 'is_active' => 1]);
        foreach ([['DEMO-KABUL', 41], ['DEMO-HERAT', 42]] as [$code, $id]) {
            $f = $this->fixture($id, true);
            DB::table('clinics')->where('id', $id)->update(['code' => $code]);
            if ($diagnoses) {
                Diagnosis::factory()->state(['clinic_id' => $id, 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'dentist_id' => $f['dentist'],
                    'diagnosis_code' => DB::table('diagnosis_codes')->orderBy('code')->value('code'), 'created_by' => $f['user']])->create();
            }
        }
        $admin = User::factory()->create();
        $role = DB::table('roles')->where('code', 'platform_admin')->value('id')
            ?? DB::table('roles')->insertGetId(['code' => 'platform_admin', 'name' => 'Platform admin', 'scope' => 'platform', 'is_system' => true]);
        DB::table('user_roles')->insert(['user_id' => $admin->id, 'role_id' => $role, 'assigned_at' => now()]);
    }

    private function giveConsent(int $clinic): void
    {
        $patient = (int) DB::table('patients')->where(['clinic_id' => $clinic, 'patient_no' => 'PT-000001'])->value('id');
        $version = ConsentTemplateVersion::factory()->forTemplate(ConsentTemplate::factory()->create(['clinic_id' => $clinic, 'consent_type' => 'ORTHODONTIC']))->create();
        DB::table('patient_consents')->insert(['clinic_id' => $clinic, 'patient_id' => $patient, 'template_version_id' => $version->id,
            'consent_status' => 'given', 'lawful_basis' => 'consent', 'captured_by' => (int) DB::table('users')->value('id'), 'given_at' => '2026-01-02 09:00:00',
            'signer_name' => 'Demo Signer', 'signer_relationship' => 'self', 'is_guardian' => 0, 'created_at' => '2026-01-02 09:00:00', 'updated_at' => '2026-01-02 09:00:00']);
    }

    public function test_nothing_is_made_without_a_diagnosis(): void
    {
        $this->callSeeder();
        $this->assertSame(0, DB::table('treatment_plan_items')->count());

        $this->demoClinics(false);
        $this->callSeeder();
        $this->assertSame(0, DB::table('treatment_plan_items')->count());
        $this->assertSame(0, DB::table('treatment_plans')->count());
    }

    public function test_seeder_is_idempotent_audited_without_fees_or_diagnoses_and_skips_what_lacks_a_consent(): void
    {
        $this->demoClinics();
        $this->callSeeder();
        // Without a given consent only the draft plan with two proposed items is made, in each demo clinic.
        $this->assertSame(['TP-DEMO-I1', 'TP-DEMO-I1'], DB::table('treatment_plans')->orderBy('id')->pluck('plan_no')->all());
        $this->assertSame(4, DB::table('treatment_plan_items')->where('status', 'proposed')->count());
        $this->assertSame(6, DB::table('clinic_services')->where('code', 'like', 'DEMO-SVC-%')->count());
        $this->assertSame(6, DB::table('clinic_service_prices')->where('unit_price', '>', 0)->count());

        $this->giveConsent(41);
        $this->giveConsent(42);
        $this->callSeeder();
        $this->callSeeder();

        $this->assertSame(4, DB::table('treatment_plans')->count());
        $this->assertSame(8, DB::table('treatment_plan_items')->count());
        $this->assertEquals(['cancelled' => 1, 'done' => 1, 'proposed' => 2],
            DB::table('treatment_plan_items')->where('clinic_id', 41)->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status')->all());
        $this->assertSame('in_progress', DB::table('treatment_plans')->where(['clinic_id' => 41, 'plan_no' => 'TP-DEMO-I2'])->value('status'));
        $this->assertSame(0, DB::table('treatment_plan_items as i')->join('diagnoses as d', 'd.id', '=', 'i.diagnosis_id')
            ->whereNotIn('d.status', ['provisional', 'confirmed'])->count());
        $this->assertSame(16, DB::table('treatment_plan_item_events')->count());
        // Three tooth links per plan (two items), added while the plan was a draft.
        $this->assertSame(12, DB::table('treatment_plan_item_teeth')->count());
        $this->assertSame(12, AuditLog::where('action', 'treatment_plan_item_tooth.added')->count());

        $this->assertSame(8, AuditLog::where('action', 'treatment_plan_item.created')->count());
        $this->assertSame(4, AuditLog::where('action', 'treatment_plan_item.accepted')->count());
        $this->assertSame(2, AuditLog::where('action', 'treatment_plan_item.completed')->count());
        $this->assertSame(2, AuditLog::where('action', 'treatment_plan_item.cancelled')->count());
        $this->assertSame(['console'], AuditLog::where('action', 'like', 'treatment_plan_item.%')->pluck('source')->unique()->values()->all());
        $everything = json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()]);
        foreach (['1500', '800.5', 'Demo plan', 'Synthetic diagnosis', 'diagnosis_id'] as $secret) {
            $this->assertStringNotContainsString($secret, $everything);
        }
    }

    public function test_seeder_rolls_back_when_audit_storage_fails_and_is_in_the_demo_list(): void
    {
        $this->demoClinics();
        DB::unprepared("CREATE TRIGGER fail_item_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'treatment_plan_item.created' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->callSeeder();
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertSame(0, DB::table('treatment_plans')->count());
            $this->assertSame(0, DB::table('treatment_plan_items')->count());
            $this->assertSame(0, DB::table('clinic_services')->where('code', 'like', 'DEMO-SVC-%')->count());
        }
        DB::unprepared('DROP TRIGGER fail_item_audit');

        $source = file_get_contents((new \ReflectionClass(DemoDataSeeder::class))->getFileName());
        $this->assertStringContainsString('DemoTreatmentPlanItemSeeder::class,', $source);
    }
}
