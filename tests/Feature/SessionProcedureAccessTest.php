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

class SessionProcedureAccessTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const ALL = [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_PLANS, Permission::VIEW_TREATMENT_PLAN_ITEMS, Permission::CANCEL_TREATMENT_PLAN_ITEMS,
        Permission::CANCEL_TREATMENT_PLANS, Permission::VIEW_TREATMENT_SESSIONS, Permission::CREATE_TREATMENT_SESSIONS, Permission::UPDATE_TREATMENT_SESSIONS,
        Permission::PROGRESS_TREATMENT_SESSIONS, Permission::SIGN_TREATMENT_SESSIONS, Permission::CANCEL_TREATMENT_SESSIONS, Permission::VIEW_SESSION_PROCEDURES,
        Permission::CREATE_SESSION_PROCEDURES, Permission::UPDATE_SESSION_PROCEDURES, Permission::PERFORM_SESSION_PROCEDURES, Permission::SIGN_SESSION_PROCEDURES,
        Permission::VOID_SESSION_PROCEDURES];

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

    public function test_full_lifecycle_is_audited_with_history_and_without_notes_fees_or_reasons(): void
    {
        $f = $this->fixture(51, true);
        $this->actingAs($this->staff($f, true));
        $p = $this->plan($f);
        $s = $this->makeSession($f, $p['plan'], false);
        $base = $this->base($f, $s);

        // Planned in a planned session; not performed there.
        $first = $this->postJson($base, $this->data($p['services'][0], ['plan_item_id' => $p['items'][0], 'actual_fee' => '1400.50', 'notes' => 'Private procedure note']))
            ->assertCreated()->assertJsonPath('status', 'planned')->json('id');
        $this->patchJson("$base/$first/perform")->assertStatus(422)->assertJsonValidationErrors('session_id');
        $this->patchJson($this->sessions($f)."/$s/start")->assertOk();

        $this->putJson("$base/$first", ['actual_fee' => 1400])->assertOk();
        $this->patchJson("$base/$first/perform")->assertOk()->assertJsonPath('status', 'performed');
        $this->putJson("$base/$first", ['notes' => 'Performed note'])->assertOk();
        $this->putJson("$base/$first", ['actual_fee' => '1'])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->putJson("$base/$first", ['notes' => 'Performed note'])->assertStatus(422)->assertJsonValidationErrors('session_procedure');

        // A planned procedure blocks completing; voiding it needs a reason.
        $second = $this->postJson($base, $this->data($p['services'][1], ['actual_fee' => '800.50']))->assertCreated()->json('id');
        $this->patchJson($this->sessions($f)."/$s/complete")->assertStatus(422)->assertJsonValidationErrors('procedures');
        $this->patchJson("$base/$second/void")->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->patchJson("$base/$second/void", ['reason' => '   '])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->patchJson("$base/$second/void", ['reason' => 'Not needed (fictional)'])->assertOk()->assertJsonPath('status', 'entered_in_error');
        $this->patchJson("$base/$second/void", ['reason' => 'Again'])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->patchJson($this->sessions($f)."/$s/complete")->assertOk();

        // An unsigned procedure blocks signing the session; a completed session takes no new procedure.
        $this->patchJson($this->sessions($f)."/$s/sign")->assertStatus(422)->assertJsonValidationErrors('procedures');
        $this->postJson($base, $this->data($p['services'][1]))->assertStatus(422)->assertJsonValidationErrors('session_id');
        $this->patchJson("$base/$first/sign")->assertOk()->assertJsonPath('status', 'signed');
        $this->putJson("$base/$first", ['notes' => 'late'])->assertStatus(422);
        $this->patchJson($this->sessions($f)."/$s/sign")->assertOk();

        // A signed session freezes every procedure, even a void.
        $this->patchJson("$base/$first/void", ['reason' => 'late'])->assertStatus(422)->assertJsonValidationErrors('session_id');
        $this->assertSame('signed', DB::table('session_procedures')->where('id', $first)->value('status'));

        $this->assertSame(['planned', 'performed', 'signed'], DB::table('session_procedure_events')->where('procedure_id', $first)->orderBy('id')->pluck('to_status')->all());
        $this->assertSame('Not needed (fictional)', DB::table('session_procedure_events')->where(['procedure_id' => $second, 'to_status' => 'entered_in_error'])->value('reason'));
        $this->assertSame(2, AuditLog::where('action', 'session_procedure.created')->count());
        $this->assertSame(2, AuditLog::where('action', 'session_procedure.updated')->count());
        foreach (['performed', 'signed', 'voided'] as $event) {
            $this->assertSame(1, AuditLog::where('action', 'session_procedure.'.$event)->count());
        }
        $everything = json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()]);
        foreach (['Private procedure note', 'Performed note', '1400', '800.50', 'Not needed', 'Again'] as $secret) {
            $this->assertStringNotContainsString($secret, $everything);
        }

        // The detail shows notes and history, no-store.
        $this->getJson("$base/$first")->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('notes', 'Performed note')
            ->assertJsonPath('actual_fee', '1400.0000')->assertJsonCount(3, 'events')->assertJsonPath('abilities.void', false);
        $this->getJson("$base/$second")->assertJsonPath('events.1.reason', 'Not needed (fictional)');
    }

    public function test_rejects_bad_input_unusable_links_and_unexpected_fields(): void
    {
        $f = $this->fixture(51, true);
        $this->actingAs($this->staff($f, true));
        $p = $this->plan($f);
        $other = $this->plan($f);
        $stranger = $this->plan($f, $f['patient2']);
        $s = $this->makeSession($f, $p['plan']);
        $base = $this->base($f, $s);
        $service = $p['services'][0];
        $inactive = ClinicService::factory()->create(['clinic_id' => 51, 'is_active' => false]);
        DB::table('treatment_plan_items')->where('id', $other['items'][1])->update(['status' => 'cancelled', 'updated_at' => '2026-12-19 06:00:00']);

        foreach ([
            ['clinic_service_id' => null], ['clinic_service_id' => 'x'], ['clinic_service_id' => 99999], ['clinic_service_id' => $inactive->id],
            ['actual_fee' => '-1'], ['actual_fee' => '1e3'], ['actual_fee' => '12.12345'], ['actual_fee' => '1.5.5'], ['actual_fee' => ''], ['actual_fee' => null],
            ['actual_fee' => '10.555'], ['currency_code' => 'XXX'], ['currency_code' => 'afn'], ['currency_code' => 'AFNN'], ['currency_code' => null],
            ['currency_code' => 'JPY', 'actual_fee' => '10.5'],
            ['notes' => str_repeat('a', 8001)], ['notes' => "bad\0text"], ['notes' => ['x']],
            ['plan_item_id' => 'x'], ['plan_item_id' => 0], ['plan_item_id' => 99999], ['plan_item_id' => $other['items'][0], 'clinic_service_id' => $other['services'][0]],
            ['plan_item_id' => $other['items'][1], 'clinic_service_id' => $other['services'][1]],
            ['plan_item_id' => $stranger['items'][0], 'clinic_service_id' => $stranger['services'][0]],
            ['plan_item_id' => $p['items'][0], 'clinic_service_id' => $p['services'][1]], ['plan_item_id' => $p['items'][0], 'currency_code' => 'USD'],
            ['status' => 'signed'], ['session_id' => 9], ['clinic_id' => 52], ['created_by' => 9], ['performed_at' => '2026-01-01 00:00:00'], ['signed_by' => 1], ['unknown' => 1],
        ] as $bad) {
            $this->postJson($base, $this->data($service, $bad))->assertStatus(422);
        }
        $this->postJson($base, ['actual_fee' => '1.00', 'currency_code' => 'AFN'])->assertStatus(422)->assertJsonValidationErrors('clinic_service_id');
        $this->postJson($base.'?x=1', $this->data($service))->assertStatus(422);
        $this->assertSame(0, DB::table('session_procedures')->count());

        // One currency per session; the plan item must match the service and currency.
        $ok = $this->postJson($base, $this->data($service, ['plan_item_id' => $p['items'][0], 'actual_fee' => '1499']))->assertCreated()->json('id');
        $this->postJson($base, $this->data($p['services'][1], ['currency_code' => 'USD']))->assertStatus(422)->assertJsonValidationErrors('currency_code');
        $this->putJson("$base/$ok", ['currency_code' => 'USD'])->assertStatus(422);
        $this->putJson("$base/$ok", ['clinic_service_id' => $p['services'][1]])->assertStatus(422)->assertJsonValidationErrors('plan_item_id');
        $this->putJson("$base/$ok", ['plan_item_id' => null, 'clinic_service_id' => $p['services'][1]])->assertOk();
        $this->putJson("$base/$ok", ['actual_fee' => '12.345'])->assertStatus(422)->assertJsonValidationErrors('actual_fee');
        $this->putJson("$base/$ok", ['status' => 'signed'])->assertStatus(422);
        $this->putJson("$base/$ok", [])->assertStatus(422);
        $this->patchJson("$base/$ok/perform", ['status' => 'x'])->assertStatus(422);
        $this->patchJson("$base/$ok/perform?x=1")->assertStatus(422);
        $this->patchJson("$base/$ok/void", ['reason' => str_repeat('a', 501)])->assertStatus(422);

        // A session without a plan takes procedures but no plan item; a voided one frees the currency.
        $loose = $this->makeSession($f);
        $this->postJson($this->base($f, $loose), $this->data($service, ['plan_item_id' => $p['items'][0]]))->assertStatus(422)->assertJsonValidationErrors('plan_item_id');
        $a = $this->postJson($this->base($f, $loose), $this->data($service, ['notes' => '   ']))->assertCreated()->json('id');
        $this->assertNull(DB::table('session_procedures')->where('id', $a)->value('notes'));
        $this->patchJson($this->base($f, $loose)."/$a/void", ['reason' => 'Wrong currency'])->assertOk();
        $this->postJson($this->base($f, $loose), $this->data($service, ['currency_code' => 'USD']))->assertCreated();
        $this->getJson($this->base($f, $loose).'/99999')->assertNotFound();
        $this->getJson($this->base($f, 99999))->assertNotFound();
    }

    public function test_listing_search_filters_sort_paging_and_options_without_notes(): void
    {
        $f = $this->fixture(51, true);
        $this->actingAs($this->staff($f, true));
        $p = $this->plan($f);
        $s = $this->makeSession($f, $p['plan']);
        $base = $this->base($f, $s);
        $a = $this->postJson($base, $this->data($p['services'][0], ['plan_item_id' => $p['items'][0], 'actual_fee' => '1500.00', 'notes' => 'Secret one']))->json('id');
        $b = $this->postJson($base, $this->data($p['services'][1], ['plan_item_id' => $p['items'][1], 'actual_fee' => '800.50', 'notes' => 'Secret two']))->json('id');
        $this->patchJson("$base/$a/perform")->assertOk();
        $code = DB::table('clinic_services')->where('id', $p['services'][1])->value('code');

        $all = $this->getJson($base)->assertOk()->assertJsonPath('total', 2)->assertJsonPath('abilities.create', true);
        $this->assertStringNotContainsString('Secret', $all->getContent());
        $this->assertArrayNotHasKey('notes', $all->json('data.0'));
        $this->getJson($base.'?status=performed')->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $a);
        $this->getJson($base.'?status=planned')->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $b);
        $this->getJson($base.'?clinic_service_id='.$p['services'][1])->assertJsonPath('total', 1);
        $this->getJson($base.'?currency_code=USD')->assertJsonPath('total', 0);
        $this->getJson($base.'?q='.strtolower($code))->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $b);
        $this->getJson($base.'?q=zzzz')->assertJsonPath('total', 0);
        $this->getJson($base.'?sort=actual_fee&dir=asc')->assertJsonPath('data.0.id', $b);
        $this->getJson($base.'?sort=actual_fee&dir=desc')->assertJsonPath('data.0.id', $a);
        $this->getJson($base.'?per_page=10&page=2')->assertOk()->assertJsonPath('total', 2)->assertJsonPath('current_page', 2);
        foreach (['?status=bogus', '?sort=notes', '?dir=sideways', '?per_page=7', '?page=0', '?currency_code=afn'] as $bad) {
            $this->getJson($base.$bad)->assertStatus(422);
        }

        $options = $this->getJson("$base/options")->assertOk()->assertJsonPath('session_currency', 'AFN')->assertJsonCount(2, 'plan_items');
        $this->assertContains('JPY', array_column($options->json('currencies'), 'code'));
        $this->assertSame(2, collect($options->json('services'))->whereIn('id', $p['services'])->count());
        $this->assertStringNotContainsString('Secret', $options->getContent());
    }

    public function test_other_clinics_branches_and_permissions_are_refused(): void
    {
        $f = $this->fixture(51, true);
        $other = $this->fixture(52, true, 'OTH');
        $dentist = $this->staff($f, true);
        $this->actingAs($dentist);
        $p = $this->plan($f);
        $s = $this->makeSession($f, $p['plan']);
        $base = $this->base($f, $s);
        $id = $this->postJson($base, $this->data($p['services'][0], ['plan_item_id' => $p['items'][0]]))->assertCreated()->json('id');

        // Another clinic's staff, and staff of another branch, see and change nothing.
        $this->actingAs($this->staff($other, true));
        $this->getJson($base)->assertForbidden();
        $this->getJson("$base/$id")->assertForbidden();
        $this->postJson($base, $this->data($p['services'][0]))->assertForbidden();
        $this->patchJson("$base/$id/void", ['reason' => 'x'])->assertForbidden();
        $this->getJson("/clinics/52/branches/{$other['branch']}/treatment-sessions/$s/procedures")->assertNotFound();
        $this->getJson("/clinics/52/branches/{$other['branch']}/treatment-sessions/$s/procedures/$id")->assertNotFound();

        // Each permission opens only its own action.
        $view = [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_SESSIONS, Permission::VIEW_SESSION_PROCEDURES];
        $this->actingAs($this->staff($f, true, $view));
        $this->getJson($base)->assertOk()->assertJsonPath('abilities.create', false);
        $this->getJson("$base/$id")->assertOk()->assertJsonPath('abilities.update', false)->assertJsonPath('abilities.void', false);
        $this->getJson("$base/options")->assertForbidden();
        $this->postJson($base, $this->data($p['services'][0]))->assertForbidden();
        $this->putJson("$base/$id", ['notes' => 'x'])->assertForbidden();
        foreach (['perform', 'sign'] as $action) {
            $this->patchJson("$base/$id/$action")->assertForbidden();
        }
        $this->patchJson("$base/$id/void", ['reason' => 'x'])->assertForbidden();
        $this->actingAs($this->staff($f, true, [...$view, Permission::CREATE_SESSION_PROCEDURES]));
        $this->postJson($base, $this->data($p['services'][1]))->assertCreated();
        $this->patchJson("$base/$id/perform")->assertForbidden();
        $this->actingAs($this->staff($f, true, [...$view, Permission::UPDATE_SESSION_PROCEDURES]));
        $this->putJson("$base/$id", ['notes' => 'x'])->assertOk();
        $this->patchJson("$base/$id/perform")->assertForbidden();

        // Without session or patient view the procedures are closed too.
        $this->actingAs($this->staff($f, true, [Permission::VIEW_PATIENTS, Permission::VIEW_SESSION_PROCEDURES]));
        $this->getJson($base)->assertForbidden();
        $this->actingAs($this->staff($f, true, [Permission::VIEW_TREATMENT_SESSIONS, Permission::VIEW_SESSION_PROCEDURES]));
        $this->getJson($base)->assertForbidden();

        // Linking a plan item needs plan item view.
        $this->actingAs($this->staff($f, true, [...$view, Permission::CREATE_SESSION_PROCEDURES]));
        $this->postJson($base, $this->data($p['services'][1], ['plan_item_id' => $p['items'][1]]))->assertForbidden();
    }

    public function test_only_the_sessions_dentist_performs_and_signs_and_a_manager_may_void(): void
    {
        $f = $this->fixture(51, true);
        $dentist = $this->staff($f, true);
        $this->actingAs($dentist);
        $p = $this->plan($f);
        $s = $this->makeSession($f, $p['plan']);
        $base = $this->base($f, $s);
        $id = $this->postJson($base, $this->data($p['services'][0]))->assertCreated()->json('id');

        $manager = $this->staff($f);
        $this->actingAs($manager);
        $this->getJson("$base/$id")->assertJsonPath('abilities.perform', false)->assertJsonPath('abilities.void', true)->assertJsonPath('abilities.update', true);
        $this->patchJson("$base/$id/perform")->assertForbidden();
        $this->actingAs($dentist);
        $this->getJson("$base/$id")->assertJsonPath('abilities.perform', true)->assertJsonPath('abilities.sign', false);
        $this->patchJson("$base/$id/perform")->assertOk();
        $this->actingAs($manager);
        $this->patchJson("$base/$id/sign")->assertForbidden();
        $this->assertSame('performed', DB::table('session_procedures')->where('id', $id)->value('status'));
        $this->actingAs($dentist);
        $this->patchJson("$base/$id/sign")->assertOk();
        $this->patchJson("$base/$id/perform")->assertStatus(422);

        // The manager may void a signed procedure while the session is open; a perform-only holder may not.
        $this->actingAs($this->staff($f, true, [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_SESSIONS, Permission::VIEW_SESSION_PROCEDURES, Permission::PERFORM_SESSION_PROCEDURES]));
        $this->patchJson("$base/$id/void", ['reason' => 'x'])->assertForbidden();
        $this->actingAs($manager);
        $this->patchJson("$base/$id/void", ['reason' => 'Signed in error (fictional)'])->assertOk()->assertJsonPath('status', 'entered_in_error');
        $this->assertNotNull(DB::table('session_procedures')->where('id', $id)->value('signed_at'));
        $this->patchJson("$base/$id/void", ['reason' => 'again'])->assertStatus(422);
        $this->getJson("$base/$id")->assertJsonPath('abilities.void', false)->assertJsonPath('abilities.update', false);
    }

    public function test_session_and_plan_item_rules_follow_the_procedures(): void
    {
        $f = $this->fixture(51, true);
        $this->actingAs($this->staff($f, true));
        $p = $this->plan($f);
        $s = $this->makeSession($f, $p['plan']);
        $sessions = $this->sessions($f);
        $base = $this->base($f, $s);

        // A plan item with a live procedure is not cancelled.
        $a = $this->postJson($base, $this->data($p['services'][0], ['plan_item_id' => $p['items'][0]]))->assertCreated()->json('id');
        $b = $this->postJson($base, $this->data($p['services'][1], ['plan_item_id' => $p['items'][1]]))->assertCreated()->json('id');
        $item = $this->items($f, $p['plan']).'/'.$p['items'][0];
        $this->getJson($item)->assertJsonPath('abilities.cancel', false);
        $this->patchJson("$item/cancel")->assertStatus(422)->assertJsonValidationErrors('status');

        // A performed procedure stops the session cancel (and the ability); a planned one is voided by it.
        $this->patchJson("$base/$a/perform")->assertOk();
        $this->getJson("$sessions/$s")->assertJsonPath('abilities.cancel', false)->assertJsonPath('procedure_counts.performed', 1)->assertJsonPath('procedure_counts.planned', 1);
        $this->patchJson("$sessions/$s/cancel")->assertStatus(422)->assertJsonValidationErrors('status');
        $this->assertSame('planned', DB::table('session_procedures')->where('id', $b)->value('status'));
        $this->patchJson("$base/$a/void", ['reason' => 'Mistake (fictional)'])->assertOk();
        $this->getJson("$sessions/$s")->assertJsonPath('abilities.cancel', true);
        $this->patchJson("$sessions/$s/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertSame('entered_in_error', DB::table('session_procedures')->where('id', $b)->value('status'));
        $this->assertSame('The treatment session was cancelled.', DB::table('session_procedure_events')->where(['procedure_id' => $b, 'to_status' => 'entered_in_error'])->value('reason'));
        $this->assertSame(2, AuditLog::where('action', 'session_procedure.voided')->count());
        $this->patchJson("$item/cancel")->assertOk();

        // Cancelling a plan cancels its planned sessions and voids their planned procedures too.
        $q = $this->plan($f);
        $planned = $this->makeSession($f, $q['plan'], false);
        $c = $this->postJson($this->base($f, $planned), $this->data($q['services'][0]))->assertCreated()->json('id');
        $this->patchJson("/clinics/51/branches/{$f['branch']}/treatment-plans/{$q['plan']}/cancel")->assertOk();
        $this->assertSame('cancelled', DB::table('treatment_sessions')->where('id', $planned)->value('status'));
        $this->assertSame('entered_in_error', DB::table('session_procedures')->where('id', $c)->value('status'));
    }

    public function test_closed_patients_audit_failures_and_private_headers(): void
    {
        $f = $this->fixture(51, true);
        $this->actingAs($this->staff($f, true));
        $p = $this->plan($f, $f['patient2']);
        $s = $this->makeSession($f, $p['plan'], true, $f['patient2']);
        $base = $this->base($f, $s);
        $planned = $this->postJson($base, $this->data($p['services'][0]))->assertCreated()->json('id');
        $performed = $this->postJson($base, $this->data($p['services'][1]))->assertCreated()->json('id');
        $this->patchJson("$base/$performed/perform")->assertOk();

        // An audit failure rolls the move and its history event back.
        DB::unprepared("CREATE TRIGGER fail_procedure_audit BEFORE INSERT ON audit_logs WHEN NEW.action = 'session_procedure.signed' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->patchJson("$base/$performed/sign");
        } catch (\Throwable) {
            // The failure may surface as an exception or as a 500; the data must be unchanged either way.
        }
        $this->assertSame('performed', DB::table('session_procedures')->where('id', $performed)->value('status'));
        $this->assertNull(DB::table('session_procedures')->where('id', $performed)->value('signed_at'));
        $this->assertSame(2, DB::table('session_procedure_events')->where('procedure_id', $performed)->count());
        DB::unprepared('DROP TRIGGER fail_procedure_audit');

        // A deceased patient gets no new procedure, edit or move; only a planned one can still be voided.
        DB::table('patients')->where('id', $f['patient2'])->update(['status' => 'deceased', 'updated_at' => '2026-12-19 06:00:00']);
        $this->postJson($base, $this->data($p['services'][0]))->assertStatus(422)->assertJsonValidationErrors('patient_id');
        $this->putJson("$base/$planned", ['notes' => 'x'])->assertStatus(422)->assertJsonValidationErrors('patient_id');
        $this->patchJson("$base/$planned/perform")->assertStatus(422)->assertJsonValidationErrors('patient_id');
        $this->patchJson("$base/$performed/sign")->assertStatus(422)->assertJsonValidationErrors('patient_id');
        $this->patchJson("$base/$performed/void", ['reason' => 'x'])->assertStatus(422)->assertJsonValidationErrors('patient_id');
        $this->getJson("$base/$planned")->assertJsonPath('abilities.update', false)->assertJsonPath('abilities.void', true);
        $this->getJson("$base/$performed")->assertJsonPath('abilities.void', false);
        $this->patchJson("$base/$planned/void", ['reason' => 'Patient deceased (fictional)'])->assertOk();

        // Every procedure response is private and never cached.
        $this->getJson($base)->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson("$base/$performed")->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson("$base/options")->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_a_browser_visit_without_permission_gets_the_forbidden_page(): void
    {
        $this->withoutVite();
        $f = $this->fixture(51, true);
        $p = $this->plan($f);
        $this->actingAs($this->staff($f, true));
        $s = $this->makeSession($f, $p['plan']);
        $base = $this->base($f, $s);

        $this->actingAs($this->staff($f, true, [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_SESSIONS]));
        $this->get($base)->assertForbidden()->assertInertia(fn ($page) => $page->component('errors/forbidden'));
    }
}
