<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\ClinicServices\ClinicService;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\Diagnoses\Diagnosis;
use App\Models\Permissions\Permission;
use App\Models\TreatmentPlans\TreatmentPlan;
use App\Models\TreatmentPlans\TreatmentPlanItem;
use App\Models\Users\User;
use Database\Seeders\DiagnosisCodes\DiagnosisCodeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProcedureToothAccessTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const ALL = [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_PLANS, Permission::VIEW_TREATMENT_PLAN_ITEMS, Permission::CANCEL_TREATMENT_PLAN_ITEMS,
        Permission::CANCEL_TREATMENT_PLANS, Permission::VIEW_TREATMENT_SESSIONS, Permission::CREATE_TREATMENT_SESSIONS, Permission::UPDATE_TREATMENT_SESSIONS,
        Permission::PROGRESS_TREATMENT_SESSIONS, Permission::SIGN_TREATMENT_SESSIONS, Permission::CANCEL_TREATMENT_SESSIONS, Permission::VIEW_SESSION_PROCEDURES,
        Permission::CREATE_SESSION_PROCEDURES, Permission::UPDATE_SESSION_PROCEDURES, Permission::PERFORM_SESSION_PROCEDURES, Permission::SIGN_SESSION_PROCEDURES,
        Permission::VOID_SESSION_PROCEDURES, Permission::VIEW_PROCEDURE_TEETH, Permission::CREATE_PROCEDURE_TEETH, Permission::UPDATE_PROCEDURE_TEETH];

    private int $n = 0;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DiagnosisCodeSeeder::class);
        foreach ([['AFN', 'Afghani', 2], ['JPY', 'Yen', 0], ['USD', 'Dollar', 2]] as [$code, $name, $minor]) {
            DB::table('currencies')->insertOrIgnore(['code' => $code, 'english_name' => $name, 'symbol' => null, 'minor_units' => $minor, 'is_active' => 1]);
        }
    }

    /**
     * @param  array<string, int>  $f
     * @param  list<string>  $permissions
     */
    private function staff(array $f, bool $dentist = false, array $permissions = self::ALL): User
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 'sp_'.$user->id, 'name' => 'Procedure staff', 'scope' => 'clinic', 'clinic_id' => $f['clinic'], 'is_system' => false]);
        foreach ($permissions as $code) {
            $p = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $p->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => $f['user']]);
        if ($dentist) {
            DB::table('employees')->where('clinic_id', $f['clinic'])->where('employee_no', 'E-1')->update(['user_id' => $user->id]);
        }

        return $user;
    }

    /** @param array<string, int> $f */
    private function sessions(array $f): string
    {
        return "/clinics/{$f['clinic']}/branches/{$f['branch']}/treatment-sessions";
    }

    /** @param array<string, int> $f */
    private function items(array $f, int $plan): string
    {
        return "/clinics/{$f['clinic']}/branches/{$f['branch']}/treatment-plans/$plan/items";
    }

    /**
     * An in-progress plan of the patient with two accepted items (services A and B, AFN).
     *
     * @param  array<string, int>  $f
     * @return array{plan: int, items: list<int>, services: list<int>}
     */
    private function plan(array $f, ?int $patient = null): array
    {
        $patient ??= $f['patient'];
        $plan = TreatmentPlan::factory()->state(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $patient, 'primary_dentist_id' => $f['dentist'],
            'plan_no' => 'TP-'.str_pad((string) ++$this->n, 6, '0', STR_PAD_LEFT), 'created_by' => $f['user']])->create();
        $items = [];
        $services = [];
        foreach ([[1, '1500.00'], [2, '800.50']] as [$priority, $fee]) {
            $service = ClinicService::factory()->create(['clinic_id' => $f['clinic']]);
            $diagnosis = Diagnosis::factory()->state(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $patient, 'dentist_id' => $f['dentist'],
                'diagnosis_code' => DB::table('diagnosis_codes')->orderBy('code')->value('code'), 'tooth_id' => DB::table('teeth')->orderBy('id')->offset(++$this->n)->value('id'),
                'created_by' => $f['user']])->create();
            $items[] = (int) TreatmentPlanItem::factory()->state(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $patient, 'plan_id' => $plan->id,
                'diagnosis_id' => $diagnosis->id, 'clinic_service_id' => $service->id, 'estimated_fee' => $fee, 'currency_code' => 'AFN', 'priority' => $priority,
                'created_by' => $f['user']])->create()->id;
            $services[] = (int) $service->id;
        }
        $version = ConsentTemplateVersion::factory()->forTemplate(ConsentTemplate::factory()->create(['clinic_id' => $f['clinic'], 'consent_type' => 'GENERAL']))->create();
        $consent = DB::table('patient_consents')->insertGetId(['clinic_id' => $f['clinic'], 'patient_id' => $patient, 'template_version_id' => $version->id,
            'consent_status' => 'given', 'lawful_basis' => 'consent', 'captured_by' => $f['user'], 'given_at' => '2026-01-02 09:00:00',
            'signer_name' => 'Demo Signer', 'signer_relationship' => 'self', 'is_guardian' => 0, 'created_at' => '2026-01-02 09:00:00', 'updated_at' => '2026-01-02 09:00:00']);
        DB::table('treatment_plans')->where('id', $plan->id)->update(['status' => 'proposed', 'consent_id' => $consent, 'updated_at' => '2026-12-19 05:00:00']);
        $from = 'draft';
        foreach (['proposed', 'accepted', 'in_progress'] as $status) {
            if ($status !== 'proposed') {
                DB::table('treatment_plans')->where('id', $plan->id)->update(['status' => $status, 'updated_at' => '2026-12-19 05:00:00']);
            }
            DB::table('treatment_plan_events')->insert(['clinic_id' => $f['clinic'], 'plan_id' => $plan->id, 'from_status' => $from, 'to_status' => $status,
                'actor_id' => $f['user'], 'occurred_at' => '2026-12-19 05:00:00']);
            $from = $status;
        }
        DB::table('treatment_plan_items')->where('plan_id', $plan->id)->update(['status' => 'accepted', 'updated_at' => '2026-12-19 05:00:00']);
        foreach ($items as $item) {
            DB::table('treatment_plan_item_events')->insert(['clinic_id' => $f['clinic'], 'item_id' => $item, 'from_status' => 'proposed', 'to_status' => 'accepted',
                'actor_id' => $f['user'], 'occurred_at' => '2026-12-19 05:00:00']);
        }

        return ['plan' => (int) $plan->id, 'items' => $items, 'services' => $services];
    }

    /**
     * A session of the patient (optionally linked to the plan), started when asked. Returns its id.
     *
     * @param  array<string, int>  $f
     */
    private function makeSession(array $f, ?int $plan = null, bool $start = true, ?int $patient = null): int
    {
        $data = ['patient_id' => $patient ?? $f['patient'], 'dentist_id' => $f['dentist']] + ($plan === null ? [] : ['plan_id' => $plan]);
        $id = (int) $this->postJson($this->sessions($f), $data)->assertCreated()->json('id');
        if ($start) {
            $this->patchJson($this->sessions($f)."/$id/start")->assertOk();
        }

        return $id;
    }

    /** @param array<string, int> $f */
    private function base(array $f, int $session): string
    {
        return $this->sessions($f)."/$session/procedures";
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function data(int $service, array $override = []): array
    {
        return $override + ['clinic_service_id' => $service, 'actual_fee' => '1500.00', 'currency_code' => 'AFN'];
    }

    /** @return list<int> */
    private function toothIds(int $count, int $offset = 0): array
    {
        return DB::table('teeth')->orderBy('id')->offset($offset)->limit($count)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /** @return list<int> */
    private function linked(int $procedure): array
    {
        return DB::table('procedure_teeth')->where('procedure_id', $procedure)->orderBy('tooth_id')->pluck('tooth_id')->map(fn ($id): int => (int) $id)->all();
    }

    private function teethUrl(string $base, int $procedure): string
    {
        return "$base/$procedure/teeth";
    }

    public function test_tooth_history_keeps_voided_procedures_out_of_the_current_chart(): void
    {
        $this->withoutVite();
        $f = $this->fixture(51, true);
        $this->actingAs($this->staff($f, true, [...self::ALL, Permission::VIEW_SENSITIVE_PATIENT_DATA,
            Permission::VIEW_PATIENT_TOOTH_EVENTS, Permission::CREATE_PATIENT_TOOTH_EVENTS]));
        config(['tooth-status-codes.reviewed_labels' => ['TEST' => 'Fixture']]);
        DB::table('tooth_status_codes')->insert(['code' => 'TEST', 'english_name' => 'Fixture', 'is_active' => true]);
        $p = $this->plan($f);
        $s = $this->makeSession($f, $p['plan']);
        $base = $this->base($f, $s);
        [$a, $b] = $this->toothIds(2);
        $id = $this->postJson($base, $this->data($p['services'][0], ['tooth_ids' => [$a]]))->assertCreated()->json('id');
        $url = "/clinics/51/branches/{$f['branch']}/patients/{$f['patient']}/tooth-events";
        $data = ['procedure_id' => $id, 'tooth_id' => $a, 'tooth_status_code' => 'TEST'];
        $this->patchJson("$base/$id/perform")->assertOk();
        $this->postJson($url, $data)->assertJsonValidationErrors('procedure_id');
        $this->patchJson("$base/$id/sign")->assertOk();
        $this->postJson($url, ['tooth_id' => $b] + $data)->assertJsonValidationErrors('tooth_id');
        $this->postJson("/clinics/51/branches/{$f['branch']}/patients/{$f['patient2']}/tooth-events", $data)->assertJsonValidationErrors('procedure_id');
        $event = $this->postJson($url, $data)->assertCreated()->json('id');
        $this->get($url)->assertInertia(fn ($page) => $page->where('chart', fn ($rows) => collect($rows)->contains('event_id', $event)));
        $this->patchJson("$base/$id/void", ['reason' => 'Synthetic error'])->assertOk();
        $this->get($url)->assertInertia(fn ($page) => $page->where('events.data.0.procedure_status', 'entered_in_error')
            ->where('chart', fn ($rows) => collect($rows)->pluck('event_id')->filter()->isEmpty()));
        $this->postJson($url, $data)->assertJsonValidationErrors('procedure_id');
    }

    public function test_teeth_ride_on_create_and_update_are_replaced_as_a_set_and_are_audited_by_id_only(): void
    {
        $f = $this->fixture(51, true);
        $this->actingAs($this->staff($f, true));
        $p = $this->plan($f);
        $s = $this->makeSession($f, $p['plan']);
        $base = $this->base($f, $s);
        [$a, $b, $c, $d] = $this->toothIds(4);

        $this->postJson($base, $this->data($p['services'][0], ['tooth_ids' => [$a, $b, $a]]))->assertStatus(422)->assertJsonValidationErrors('tooth_ids.0');
        $id = $this->postJson($base, $this->data($p['services'][0], ['tooth_ids' => [$a, $b]]))->assertCreated()->json('id');
        $this->assertSame([$a, $b], $this->linked($id));
        $this->assertSame(2, AuditLog::where('action', 'procedure_tooth.added')->count());

        // A whole-set replace adds and removes in one call; the same set again changes nothing and is not audited.
        $this->putJson($this->teethUrl($base, $id), ['tooth_ids' => [$b, $c, $d]])->assertOk();
        $this->assertSame([$b, $c, $d], $this->linked($id));
        $this->putJson($this->teethUrl($base, $id), ['tooth_ids' => [$d, $c, $b]])->assertOk();
        $this->assertSame(4, AuditLog::where('action', 'procedure_tooth.added')->count());
        $this->assertSame(1, AuditLog::where('action', 'procedure_tooth.removed')->count());

        // The procedure update carries teeth too; teeth alone are enough to count as a change, an empty set removes all.
        $this->putJson("$base/$id", ['tooth_ids' => [$a]])->assertOk();
        $this->assertSame([$a], $this->linked($id));
        $this->putJson("$base/$id", ['notes' => 'With teeth note', 'tooth_ids' => []])->assertOk();
        $this->assertSame([], $this->linked($id));
        $this->putJson("$base/$id", ['tooth_ids' => []])->assertStatus(422)->assertJsonValidationErrors('session_procedure');
        $this->assertSame(1, AuditLog::where('action', 'session_procedure.updated')->count(), 'a teeth-only change is audited as teeth, not as a procedure update');

        $everything = json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()]);
        foreach (['With teeth note', 'tooth_code', 'tooth_name', '"11"'] as $secret) {
            $this->assertStringNotContainsString($secret, $everything);
        }
        $this->assertSame(['tooth_id'], DB::table('audit_log_changes')->whereIn('audit_log_id', AuditLog::where('action', 'like', 'procedure_tooth.%')->pluck('id'))->pluck('field')->unique()->values()->all());

        // The detail and list show the teeth; the list gives codes only.
        $this->putJson($this->teethUrl($base, $id), ['tooth_ids' => [$a, $b]])->assertOk();
        $codes = DB::table('teeth')->whereIn('id', [$a, $b])->orderBy('tooth_code')->pluck('tooth_code')->all();
        $this->getJson("$base/$id")->assertJsonCount(2, 'teeth_list')->assertJsonPath('teeth_list.0.tooth_code', $codes[0])->assertJsonPath('abilities.teeth', true);
        $this->getJson($this->teethUrl($base, $id))->assertOk()->assertJsonCount(2, 'data')->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson($base)->assertJsonPath('data.0.tooth_codes', implode(',', $codes));
    }

    public function test_bad_tooth_input_and_frozen_procedures_are_refused(): void
    {
        $f = $this->fixture(51, true);
        $this->actingAs($this->staff($f, true));
        $p = $this->plan($f);
        $s = $this->makeSession($f, $p['plan']);
        $base = $this->base($f, $s);
        [$a, $b] = $this->toothIds(2);
        $id = $this->postJson($base, $this->data($p['services'][0], ['tooth_ids' => [$a]]))->assertCreated()->json('id');
        $url = $this->teethUrl($base, $id);

        foreach ([[], ['tooth_ids' => 'x'], ['tooth_ids' => ['x']], ['tooth_ids' => [0]], ['tooth_ids' => [-1]], ['tooth_ids' => [1.5]], ['tooth_ids' => range(1, 53)],
            ['tooth_ids' => [$a], 'status' => 'signed'], ['tooth_ids' => [$a], 'notes' => 'x'], ['tooth_ids' => [[1]]]] as $bad) {
            $this->putJson($url, $bad)->assertStatus(422);
        }
        $this->putJson($url.'?x=1', ['tooth_ids' => [$a]])->assertStatus(422);
        $this->putJson($url, ['tooth_ids' => [$a, 99999]])->assertStatus(422)->assertJsonValidationErrors('tooth_ids');
        $this->postJson($base, $this->data($p['services'][1], ['tooth_ids' => [99999]]))->assertStatus(422)->assertJsonValidationErrors('tooth_ids');
        $this->assertSame(1, DB::table('session_procedures')->count(), 'a bad tooth rolls the whole create back');
        $this->assertSame([$a], $this->linked($id));

        // Frozen once performed: the same set is fine, any change is refused.
        $this->patchJson("$base/$id/perform")->assertOk();
        $this->putJson($url, ['tooth_ids' => [$a]])->assertOk();
        $this->putJson($url, ['tooth_ids' => [$a, $b]])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->putJson($url, ['tooth_ids' => []])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->putJson("$base/$id", ['notes' => 'Performed note', 'tooth_ids' => [$b]])->assertStatus(422);
        $this->assertSame([$a], $this->linked($id));
        $this->getJson("$base/$id")->assertJsonPath('abilities.teeth', false);

        // A voided procedure keeps its teeth.
        $other = $this->postJson($base, $this->data($p['services'][1], ['tooth_ids' => [$b]]))->assertCreated()->json('id');
        $this->patchJson("$base/$other/void", ['reason' => 'Wrong (fictional)'])->assertOk();
        $this->assertSame([$b], $this->linked($other));
        $this->putJson($this->teethUrl($base, $other), ['tooth_ids' => []])->assertStatus(422)->assertJsonValidationErrors('status');
    }

    public function test_each_tooth_permission_opens_only_its_own_change(): void
    {
        $f = $this->fixture(51, true);
        $other = $this->fixture(52, true, 'OTH');
        $this->actingAs($this->staff($f, true));
        $p = $this->plan($f);
        $s = $this->makeSession($f, $p['plan']);
        $base = $this->base($f, $s);
        [$a, $b, $c] = $this->toothIds(3);
        $id = $this->postJson($base, $this->data($p['services'][0], ['tooth_ids' => [$a, $b]]))->assertCreated()->json('id');
        $url = $this->teethUrl($base, $id);
        $view = [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_SESSIONS, Permission::VIEW_SESSION_PROCEDURES];

        // Another clinic is denied outright.
        $this->actingAs($this->staff($other, true));
        $this->getJson($url)->assertForbidden();
        $this->putJson($url, ['tooth_ids' => [$a]])->assertForbidden();

        // Without tooth view the routes, the detail's list and the list codes are closed.
        $this->actingAs($this->staff($f, true, [...$view, Permission::UPDATE_SESSION_PROCEDURES]));
        $this->getJson($url)->assertForbidden();
        $this->putJson($url, ['tooth_ids' => [$a]])->assertForbidden();
        $this->getJson("$base/$id")->assertOk()->assertJsonPath('teeth_list', null);
        $this->getJson($base)->assertJsonPath('data.0.tooth_codes', null);

        // View alone reads but changes nothing, not even a same-set call without the procedure permission.
        $this->actingAs($this->staff($f, true, [...$view, Permission::VIEW_PROCEDURE_TEETH]));
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data');
        $this->putJson($url, ['tooth_ids' => [$a, $b]])->assertForbidden();
        $this->getJson("$base/$id")->assertJsonPath('abilities.teeth', false);

        // The procedure update permission without tooth create or update changes no teeth.
        $this->actingAs($this->staff($f, true, [...$view, Permission::UPDATE_SESSION_PROCEDURES, Permission::VIEW_PROCEDURE_TEETH]));
        $this->putJson($url, ['tooth_ids' => [$a, $b, $c]])->assertForbidden();
        $this->putJson($url, ['tooth_ids' => [$a]])->assertForbidden();
        $this->putJson($url, ['tooth_ids' => [$a, $b]])->assertOk();
        $this->assertSame([$a, $b], $this->linked($id));

        // Add needs create, remove needs update; a mixed replace needs both.
        $this->actingAs($this->staff($f, true, [...$view, Permission::UPDATE_SESSION_PROCEDURES, Permission::VIEW_PROCEDURE_TEETH, Permission::CREATE_PROCEDURE_TEETH]));
        $this->putJson($url, ['tooth_ids' => [$a, $b, $c]])->assertOk();
        $this->putJson($url, ['tooth_ids' => [$a, $c]])->assertForbidden();
        $this->actingAs($this->staff($f, true, [...$view, Permission::UPDATE_SESSION_PROCEDURES, Permission::VIEW_PROCEDURE_TEETH, Permission::UPDATE_PROCEDURE_TEETH]));
        $this->putJson($url, ['tooth_ids' => [$a, $b, $c]])->assertOk();
        $this->putJson($url, ['tooth_ids' => [$a, $c]])->assertOk();
        $this->putJson($url, ['tooth_ids' => [$a, $b, $c]])->assertForbidden();
        $this->assertSame([$a, $c], $this->linked($id));

        // Teeth on create also need the create permissions of both kinds; the procedure alone is still allowed without teeth.
        $this->actingAs($this->staff($f, true, [...$view, Permission::CREATE_SESSION_PROCEDURES]));
        $this->postJson($base, $this->data($p['services'][1], ['tooth_ids' => [$a]]))->assertForbidden();
        $this->postJson($base, $this->data($p['services'][1]))->assertCreated();
        $this->assertSame(1, DB::table('session_procedures')->where('status', 'planned')->where('clinic_service_id', $p['services'][1])->count());
    }

    public function test_closed_patients_and_audit_failures_leave_teeth_unchanged(): void
    {
        $f = $this->fixture(51, true);
        $this->actingAs($this->staff($f, true));
        $p = $this->plan($f, $f['patient2']);
        $s = $this->makeSession($f, $p['plan'], true, $f['patient2']);
        $base = $this->base($f, $s);
        [$a, $b] = $this->toothIds(2);
        $id = $this->postJson($base, $this->data($p['services'][0], ['tooth_ids' => [$a]]))->assertCreated()->json('id');
        $url = $this->teethUrl($base, $id);

        DB::unprepared("CREATE TRIGGER fail_tooth_audit BEFORE INSERT ON audit_logs WHEN NEW.action = 'procedure_tooth.added' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->putJson($url, ['tooth_ids' => [$a, $b]]);
        } catch (\Throwable) {
            // The failure may surface as an exception or a 500; the links must be unchanged either way.
        }
        $this->assertSame([$a], $this->linked($id));
        try {
            $this->postJson($base, $this->data($p['services'][1], ['tooth_ids' => [$a]]));
        } catch (\Throwable) {
            // As above: the procedure and its teeth roll back together.
        }
        $this->assertSame(1, DB::table('session_procedures')->count());
        DB::unprepared('DROP TRIGGER fail_tooth_audit');

        DB::table('patients')->where('id', $f['patient2'])->update(['status' => 'deceased', 'updated_at' => '2026-12-19 06:00:00']);
        $this->putJson($url, ['tooth_ids' => [$a, $b]])->assertStatus(422)->assertJsonValidationErrors('patient_id');
        $this->putJson($url, ['tooth_ids' => []])->assertStatus(422)->assertJsonValidationErrors('patient_id');
        $this->assertSame([$a], $this->linked($id));
        $this->getJson("$base/$id")->assertJsonPath('abilities.teeth', false);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_options_offer_the_tooth_catalog_and_the_plan_items_tooth_only_with_tooth_view(): void
    {
        $f = $this->fixture(51, true);
        $this->actingAs($this->staff($f, true));
        $p = $this->plan($f);
        $s = $this->makeSession($f, $p['plan']);
        $base = $this->base($f, $s);

        $options = $this->getJson("$base/options")->assertOk();
        $this->assertCount(52, $options->json('teeth'));
        $itemTooth = DB::table('diagnoses')->join('treatment_plan_items as i', 'i.diagnosis_id', '=', 'diagnoses.id')->where('i.id', $p['items'][0])->value('diagnoses.tooth_id');
        $this->assertSame((int) $itemTooth, (int) collect($options->json('plan_items'))->firstWhere('id', $p['items'][0])['tooth_id']);

        $this->actingAs($this->staff($f, true, [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_SESSIONS, Permission::VIEW_SESSION_PROCEDURES, Permission::CREATE_SESSION_PROCEDURES]));
        $this->assertSame([], $this->getJson("$base/options")->assertOk()->json('teeth'));
    }

    public function test_teeth_are_labelled_with_the_clinics_own_numbering_system(): void
    {
        $f = $this->fixture(51, true);
        $this->actingAs($this->staff($f, true));
        $p = $this->plan($f);
        $s = $this->makeSession($f, $p['plan']);
        $base = $this->base($f, $s);
        $tooth = (int) DB::table('teeth')->where('tooth_code', '11')->value('id');
        $id = $this->postJson($base, $this->data($p['services'][0], ['tooth_ids' => [$tooth]]))->assertCreated()->json('id');

        // FDI by default (no settings row), then the clinic's Universal numbering.
        $this->getJson("$base/$id")->assertJsonPath('teeth_list.0.display_code', '11');
        $universal = DB::table('tooth_number_mappings')->where(['tooth_id' => $tooth, 'numbering_system_code' => 'universal'])->value('display_code');
        $this->assertNotNull($universal);
        DB::table('clinic_settings')->insert(['clinic_id' => 51, 'default_dental_numbering_code' => 'universal', 'created_at' => '2026-12-19 04:00:00', 'updated_at' => '2026-12-19 04:00:00']);
        $this->getJson("$base/$id")->assertJsonPath('teeth_list.0.display_code', $universal)->assertJsonPath('teeth_list.0.tooth_code', '11');
        $this->getJson($this->teethUrl($base, $id))->assertJsonPath('data.0.display_code', $universal);
        $this->getJson($base)->assertJsonPath('data.0.tooth_codes', $universal);
        $this->assertSame($universal, collect($this->getJson("$base/options")->json('teeth'))->firstWhere('id', $tooth)['display_code']);
    }
}
