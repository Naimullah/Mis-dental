<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\ClinicServices\ClinicService;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\Diagnoses\Diagnosis;
use App\Models\Permissions\Permission;
use App\Models\TreatmentPlans\TreatmentPlan;
use App\Models\Users\User;
use Database\Seeders\DiagnosisCodes\DiagnosisCodeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TreatmentPlanAccessTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const ALL = [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_PLANS, Permission::CREATE_TREATMENT_PLANS, Permission::UPDATE_TREATMENT_PLANS,
        Permission::PROPOSE_TREATMENT_PLANS, Permission::ACCEPT_TREATMENT_PLANS, Permission::REJECT_TREATMENT_PLANS, Permission::PROGRESS_TREATMENT_PLANS,
        Permission::CANCEL_TREATMENT_PLANS, Permission::REVISE_TREATMENT_PLANS];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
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
        $role = DB::table('roles')->insertGetId(['code' => 'tp_'.$user->id, 'name' => 'Plan staff', 'scope' => 'clinic', 'clinic_id' => $f['clinic'], 'is_system' => false]);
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
    private function url(array $f): string
    {
        return "/clinics/{$f['clinic']}/branches/{$f['branch']}/treatment-plans";
    }

    /** @param array<string, int> $f */
    private function consent(array $f, string $type = 'GENERAL', string $status = 'given', ?int $patient = null): int
    {
        $version = ConsentTemplateVersion::factory()->forTemplate(ConsentTemplate::factory()->create(['clinic_id' => $f['clinic'], 'consent_type' => $type]))->create();

        return DB::table('patient_consents')->insertGetId(['clinic_id' => $f['clinic'], 'patient_id' => $patient ?? $f['patient'], 'template_version_id' => $version->id,
            'consent_status' => $status, 'lawful_basis' => 'consent', 'captured_by' => $f['user'], 'given_at' => $status === 'draft' ? null : '2026-01-02 09:00:00',
            'withdrawn_at' => $status === 'withdrawn' ? '2026-01-03 09:00:00' : null,
            'signer_name' => 'Demo Signer', 'signer_relationship' => 'self', 'is_guardian' => 0, 'created_at' => '2026-01-02 09:00:00', 'updated_at' => '2026-01-02 09:00:00']);
    }

    /**
     * @param  array<string, int>  $f
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function data(array $f, array $override = []): array
    {
        return $override + ['patient_id' => $f['patient'], 'primary_dentist_id' => $f['dentist'], 'plan_date' => now()->subDay()->format('Y-m-d'),
            'notes' => "ملاحظات محرمانه\nPrivate plan notes"];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DiagnosisCodeSeeder::class);
        DB::table('currencies')->insertOrIgnore(['code' => 'AFN', 'english_name' => 'Afghani', 'symbol' => null, 'minor_units' => 2, 'is_active' => 1]);
    }

    /**
     * A proposed item (one open diagnosis of the patient, one clinic service) on a draft plan, written straight to the tables.
     *
     * @param  array<string, int>  $f
     */
    private function addItem(array $f, int $planId): int
    {
        $patient = (int) DB::table('treatment_plans')->where('id', $planId)->value('patient_id');
        $diagnosis = DB::table('diagnoses')->where(['clinic_id' => $f['clinic'], 'patient_id' => $patient])->value('id')
            ?? Diagnosis::factory()->state(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $patient, 'dentist_id' => $f['dentist'],
                'diagnosis_code' => DB::table('diagnosis_codes')->orderBy('code')->value('code'), 'created_by' => $f['user']])->create()->id;
        $service = DB::table('clinic_services')->where('clinic_id', $f['clinic'])->value('id') ?? ClinicService::factory()->create(['clinic_id' => $f['clinic']])->id;
        $id = DB::table('treatment_plan_items')->insertGetId(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $patient, 'plan_id' => $planId,
            'diagnosis_id' => $diagnosis, 'clinic_service_id' => $service, 'estimated_fee' => '1500.50', 'currency_code' => 'AFN', 'priority' => 1, 'status' => 'proposed',
            'created_by' => $f['user'], 'created_at' => '2026-12-19 04:00:00', 'updated_at' => '2026-12-19 04:00:00']);
        DB::table('treatment_plan_item_events')->insert(['clinic_id' => $f['clinic'], 'item_id' => $id, 'from_status' => null, 'to_status' => 'proposed',
            'actor_id' => $f['user'], 'occurred_at' => '2026-12-19 04:00:00']);

        return $id;
    }

    /** Marks every accepted item of the plan done, so the plan can be completed. */
    private function finishItems(int $planId): void
    {
        DB::table('treatment_plan_items')->where('plan_id', $planId)->where('status', 'accepted')->update(['status' => 'done', 'updated_at' => '2026-12-19 07:00:00']);
    }

    /** @param array<string, int> $f */
    private function make(array $f, array $override = [], bool $withItem = true): int
    {
        $id = (int) $this->postJson($this->url($f), $this->data($f, $override))->assertCreated()->json('id');
        if ($withItem) {
            $this->addItem($f, $id);
        }

        return $id;
    }

    public function test_full_lifecycle_is_audited_with_history_plan_numbers_and_without_notes(): void
    {
        $f = $this->fixture(51);
        $url = $this->url($f);
        $consent = $this->consent($f);
        $dentist = $this->staff($f, true);
        $desk = $this->staff($f, false, [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_PLANS, Permission::ACCEPT_TREATMENT_PLANS, Permission::REJECT_TREATMENT_PLANS]);

        $this->actingAs($dentist)->postJson($url, $this->data($f))->assertCreated()->assertJsonPath('status', 'draft')->assertJsonPath('plan_no', 'TP-000001')
            ->assertJsonMissingPath('notes');
        $id = TreatmentPlan::sole()->id;
        $this->addItem($f, $id);
        $this->getJson("$url/$id")->assertJsonPath('notes', "ملاحظات محرمانه\nPrivate plan notes")->assertJsonPath('patient_no', 'PT-000001')
            ->assertJsonPath('abilities.update', true)->assertJsonPath('abilities.propose', true)->assertJsonPath('abilities.accept', false)
            ->assertJsonPath('abilities.cancel', true)->assertJsonPath('abilities.revise', false)->assertHeader('Cache-Control', 'no-store, private');
        $this->putJson("$url/$id", ['notes' => 'Edited notes', 'plan_date' => '2026-12-01'])->assertOk()->assertJsonPath('status', 'draft');
        $this->patchJson("$url/$id/propose")->assertStatus(422)->assertJsonValidationErrors('consent_id');
        $this->patchJson("$url/$id/propose", ['consent_id' => $consent])->assertOk()->assertJsonPath('status', 'proposed');
        $this->putJson("$url/$id", ['notes' => 'Late edit'])->assertStatus(422);

        $this->actingAs($desk)->getJson("$url/$id")->assertJsonPath('abilities.accept', true)->assertJsonPath('abilities.reject', true)->assertJsonPath('abilities.propose', false);
        $this->patchJson("$url/$id/accept")->assertOk()->assertJsonPath('status', 'accepted');
        $this->patchJson("$url/$id/accept")->assertStatus(422);
        $this->patchJson("$url/$id/start")->assertForbidden();

        $this->actingAs($dentist);
        $this->patchJson("$url/$id/complete")->assertStatus(422);
        $this->patchJson("$url/$id/start")->assertOk()->assertJsonPath('status', 'in_progress');
        $this->patchJson("$url/$id/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
        $this->patchJson("$url/$id/complete")->assertStatus(422);

        // A second plan runs to completion; a third is rejected; plan numbers keep counting.
        $second = $this->make($f);
        $this->patchJson("$url/$second/propose", ['consent_id' => $consent])->assertOk();
        $this->actingAs($desk)->patchJson("$url/$second/accept")->assertOk();
        $this->actingAs($dentist)->patchJson("$url/$second/start")->assertOk();
        $this->patchJson("$url/$second/complete")->assertStatus(422)->assertJsonValidationErrors('items');
        $this->finishItems($second);
        $this->patchJson("$url/$second/complete")->assertOk()->assertJsonPath('status', 'completed');
        $this->getJson("$url/$second")->assertJsonPath('abilities', ['update' => false, 'propose' => false, 'accept' => false, 'reject' => false, 'start' => false,
            'complete' => false, 'cancel' => false, 'revise' => false])->assertJsonCount(5, 'events');
        $third = $this->make($f, ['plan_date' => now()->format('Y-m-d')]);
        $this->patchJson("$url/$third/propose", ['consent_id' => $consent])->assertOk();
        $this->actingAs($desk)->patchJson("$url/$third/reject")->assertOk()->assertJsonPath('status', 'rejected');
        $this->assertSame(['TP-000001', 'TP-000002', 'TP-000003'], TreatmentPlan::orderBy('id')->pluck('plan_no')->all());
        $this->assertSame(3, DB::table('treatment_plans')->count());
        $this->assertSame([null, 'draft', 'proposed', 'accepted', 'in_progress'], DB::table('treatment_plan_events')->where('plan_id', $id)->orderBy('id')->pluck('from_status')->all());

        foreach (['created' => 3, 'updated' => 1, 'proposed' => 3, 'accepted' => 2, 'rejected' => 1, 'started' => 2, 'completed' => 1, 'cancelled' => 1] as $event => $count) {
            $this->assertSame($count, AuditLog::where('action', 'treatment_plan.'.$event)->where('clinic_id', 51)->count(), $event);
        }
        $everything = json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get(), DB::table('treatment_plan_events')->get()]);
        foreach (['Private plan notes', 'ملاحظات محرمانه', 'Edited notes', 'Late edit'] as $secret) {
            $this->assertStringNotContainsString($secret, $everything);
        }
    }

    public function test_rejects_bad_input_unusable_consents_and_unexpected_fields(): void
    {
        $f = $this->fixture(51);
        $other = $this->fixture(52);
        $url = $this->url($f);
        $withdrawn = $this->consent($f, 'GENERAL', 'withdrawn');
        $radiography = $this->consent($f, 'RADIOGRAPHY');
        $draftConsent = $this->consent($f, 'GENERAL', 'draft');
        $otherPatient = $this->consent($f, 'GENERAL', 'given', $f['patient2']);
        $otherClinic = $this->consent($other);
        $this->actingAs($this->staff($f, true));

        foreach ([
            ['plan_date' => now()->addDay()->format('Y-m-d')], ['plan_date' => '2026-02-30'], ['plan_date' => '19/12/2026'], ['plan_date' => null],
            ['notes' => str_repeat('x', 2001)], ['primary_dentist_id' => null], ['primary_dentist_id' => 99999], ['primary_dentist_id' => $other['dentist']],
            ['consent_id' => $withdrawn], ['consent_id' => $radiography], ['consent_id' => $draftConsent], ['consent_id' => $otherPatient],
            ['consent_id' => $otherClinic], ['consent_id' => 99999], ['status' => 'accepted'], ['plan_no' => 'TP-9'], ['created_by' => 1], ['supersedes_plan_id' => 1],
        ] as $bad) {
            $this->postJson($url, $this->data($f, $bad))->assertStatus(in_array($bad['primary_dentist_id'] ?? 0, [99999, $other['dentist']], true) ? 403 : 422);
        }
        $this->postJson($url.'?x=1', $this->data($f))->assertStatus(422);
        $this->postJson($url, $this->data($f, ['patient_id' => $other['patient']]))->assertNotFound();
        $this->assertSame(0, TreatmentPlan::count());

        // A dentist whose assignment ended cannot be named.
        DB::table('dentist_branch_assignments')->where('dentist_id', $f['dentist'])->update(['ends_on' => '2026-01-31']);
        $this->postJson($url, $this->data($f))->assertStatus(422)->assertJsonValidationErrors('primary_dentist_id');
        DB::table('dentist_branch_assignments')->where('dentist_id', $f['dentist'])->update(['ends_on' => null]);

        $id = $this->make($f, ['consent_id' => $this->consent($f)]);
        $this->putJson("$url/$id", [])->assertStatus(422);
        $this->putJson("$url/$id", ['plan_no' => 'TP-5'])->assertStatus(422);
        $this->putJson("$url/$id", ['patient_id' => $f['patient2']])->assertStatus(422);
        $this->putJson("$url/$id", ['consent_id' => $radiography])->assertStatus(422);
        $this->putJson("$url/$id", ['plan_date' => now()->addDays(2)->format('Y-m-d')])->assertStatus(422);
        $this->putJson("$url/$id", ['notes' => null, 'consent_id' => null])->assertOk();
        $this->assertNull(TreatmentPlan::find($id)->consent_id);
        $this->patchJson("$url/$id/propose", ['consent_id' => $withdrawn])->assertStatus(422);
        $this->patchJson("$url/$id/propose", ['x' => 1])->assertStatus(422);
        $this->assertSame('draft', TreatmentPlan::find($id)->status->value);
    }

    public function test_a_withdrawn_consent_stops_forward_moves_but_not_completion_or_cancellation(): void
    {
        $f = $this->fixture(51);
        $url = $this->url($f);
        $dentist = $this->staff($f, true);
        $this->actingAs($dentist);
        $consent = $this->consent($f);
        $id = $this->make($f, ['consent_id' => $consent]);
        $this->patchJson("$url/$id/propose")->assertOk();
        DB::table('patient_consents')->where('id', $consent)->update(['consent_status' => 'withdrawn', 'withdrawn_at' => '2026-01-04 09:00:00']);
        $this->getJson("$url/$id")->assertJsonPath('consent_given', false)->assertJsonPath('abilities.accept', false);
        $this->patchJson("$url/$id/accept")->assertStatus(422)->assertJsonValidationErrors('consent_id');
        $this->assertSame('proposed', TreatmentPlan::find($id)->status->value);

        // A plan already running can still be completed or cancelled when the consent is withdrawn later.
        $given = $this->consent($f);
        $run = $this->make($f, ['consent_id' => $given]);
        foreach (['propose', 'accept', 'start'] as $action) {
            $this->patchJson("$url/$run/$action")->assertOk();
        }
        DB::table('patient_consents')->where('id', $given)->update(['consent_status' => 'withdrawn', 'withdrawn_at' => '2026-01-04 09:00:00']);
        $this->finishItems($run);
        $this->patchJson("$url/$run/complete")->assertOk()->assertJsonPath('status', 'completed');
        $this->patchJson("$url/$id/cancel")->assertOk();
    }

    public function test_a_new_version_replaces_an_accepted_plan_when_it_is_accepted(): void
    {
        $f = $this->fixture(51);
        $url = $this->url($f);
        $consent = $this->consent($f);
        $dentist = $this->staff($f, true);
        $this->actingAs($dentist);
        $old = $this->make($f, ['consent_id' => $consent]);
        $this->postJson("$url/$old/revise")->assertStatus(422);
        $this->patchJson("$url/$old/propose")->assertOk();
        $this->postJson("$url/$old/revise")->assertStatus(422);
        $this->patchJson("$url/$old/accept")->assertOk();
        $this->getJson("$url/$old")->assertJsonPath('abilities.revise', true);

        $new = (int) $this->postJson("$url/$old/revise")->assertCreated()->assertJsonPath('status', 'draft')->assertJsonPath('plan_no', 'TP-000002')->json('id');
        $this->postJson("$url/$old/revise")->assertStatus(422);
        $this->getJson("$url/$old")->assertJsonPath('superseded_by.plan_no', 'TP-000002')->assertJsonPath('abilities.revise', false);
        $this->getJson("$url/$new")->assertJsonPath('supersedes_plan_no', 'TP-000001')->assertJsonPath('notes', "ملاحظات محرمانه\nPrivate plan notes")
            ->assertJsonPath('consent.id', $consent);
        $this->assertSame('accepted', TreatmentPlan::find($old)->status->value);
        $this->patchJson("$url/$new/propose")->assertOk();
        $this->patchJson("$url/$new/accept")->assertOk()->assertJsonPath('status', 'accepted');

        $this->assertSame(['superseded', 'accepted'], [TreatmentPlan::find($old)->status->value, TreatmentPlan::find($new)->status->value]);
        $this->assertSame(['accepted'], DB::table('treatment_plan_events')->where(['plan_id' => $old, 'to_status' => 'superseded'])->pluck('from_status')->all());
        $this->assertSame(1, AuditLog::where('action', 'treatment_plan.superseded')->count());
        $this->patchJson("$url/$old/cancel")->assertStatus(422);
        $this->patchJson("$url/$old/start")->assertStatus(422);
        $this->getJson("$url/$old")->assertJsonPath('events.3.to_status', 'superseded');

        // Only the primary dentist makes a new version.
        $this->actingAs($this->staff($f))->postJson("$url/$new/revise")->assertForbidden();
        // A new version of a plan whose consent was withdrawn starts without a consent.
        DB::table('patient_consents')->where('id', $consent)->update(['consent_status' => 'withdrawn', 'withdrawn_at' => '2026-01-04 09:00:00']);
        $third = (int) $this->actingAs($dentist)->postJson("$url/$new/revise")->assertCreated()->json('id');
        $this->assertNull(TreatmentPlan::find($third)->consent_id);
    }

    public function test_listing_search_filters_sorting_and_pagination_never_expose_notes(): void
    {
        $f = $this->fixture(51);
        $url = $this->url($f);
        $consent = $this->consent($f);
        $this->actingAs($this->staff($f, true));
        $a = $this->make($f, ['plan_date' => '2026-12-01']);
        $b = $this->make($f, ['plan_date' => '2026-12-10', 'patient_id' => $f['patient2']]);
        $c = $this->make($f, ['plan_date' => '2026-12-15']);
        $this->patchJson("$url/$a/propose", ['consent_id' => $consent])->assertOk();
        $this->patchJson("$url/$c/cancel")->assertOk();

        $list = $this->getJson($url)->assertOk()->assertJsonPath('total', 3)->assertJsonMissingPath('data.0.notes');
        $this->assertStringNotContainsString('Private plan notes', $list->getContent());
        $this->assertSame([$c, $b, $a], array_column($list->json('data'), 'id'));
        $this->getJson("$url?q=PT-000002")->assertJsonPath('total', 1)->assertJsonPath('data.0.patient_no', 'PT-000002');
        $this->getJson("$url?q=tp-000001")->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $a);
        $this->getJson("$url?status=proposed")->assertJsonPath('total', 1);
        $this->getJson("$url?status=cancelled")->assertJsonPath('total', 1);
        $this->getJson("$url?patient_id={$f['patient']}")->assertJsonPath('total', 2);
        $this->getJson("$url?primary_dentist_id={$f['dentist']}")->assertJsonPath('total', 3);
        $this->getJson("$url?from=2026-12-05&to=2026-12-12")->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $b);
        $this->getJson("$url?sort=plan_date&dir=asc")->assertJsonPath('data.0.id', $a);
        $this->getJson("$url?sort=plan_no&dir=desc&per_page=10")->assertJsonPath('data.0.id', $c);
        $this->getJson("$url?per_page=10&page=2")->assertJsonCount(0, 'data');
        $this->getJson("$url?per_page=7")->assertStatus(422);
        $this->getJson("$url?sort=notes")->assertStatus(422);
        $this->getJson("$url?status=deleted")->assertStatus(422);

        $options = $this->getJson("$url/options?q=000001")->assertOk()->json();
        $this->assertSame([$f['patient']], array_column($options['patients'], 'id'));
        $this->assertSame([$f['dentist']], array_column($options['dentists'], 'id'));
        $this->assertSame([], $options['consents']);
        $this->consent($f, 'RADIOGRAPHY');
        $this->getJson("$url/options?patient_id={$f['patient']}")->assertJsonPath('patients', [])->assertJsonCount(1, 'consents')->assertJsonPath('consents.0.id', $consent)
            ->assertJsonPath('consents.0.consent_type', 'GENERAL');
        $this->getJson("$url/options?patient_id=99999")->assertJsonPath('consents', []);
    }

    public function test_other_clinics_and_branches_and_missing_permissions_cannot_read_change_or_link(): void
    {
        $f = $this->fixture(51);
        $other = $this->fixture(52);
        $url = $this->url($f);
        $consent = $this->consent($f);
        $this->actingAs($this->staff($f, true));
        $id = $this->make($f, ['consent_id' => $consent]);
        $before = DB::table('treatment_plans')->first();

        $this->actingAs($this->staff($other, true))->postJson($this->url($other), $this->data($other, ['patient_id' => $f['patient']]))->assertNotFound();
        $this->postJson($this->url($other), $this->data($other, ['primary_dentist_id' => $f['dentist']]))->assertForbidden();
        $this->postJson($this->url($other), $this->data($other, ['consent_id' => $consent]))->assertStatus(422);
        $this->getJson($this->url($other))->assertOk()->assertJsonPath('total', 0);
        $this->getJson($this->url($other)."/$id")->assertNotFound();
        foreach (['propose', 'accept', 'reject', 'start', 'complete', 'cancel'] as $action) {
            $this->patchJson($this->url($other)."/$id/$action")->assertNotFound();
        }
        $this->putJson($this->url($other)."/$id", ['notes' => 'x'])->assertNotFound();
        $this->postJson($this->url($other)."/$id/revise")->assertNotFound();
        $this->getJson("$url/$id")->assertForbidden();
        $this->patchJson("$url/$id/cancel")->assertForbidden();
        $this->getJson($url)->assertForbidden();

        $second = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);
        $this->actingAs($this->staff(['branch' => $second] + $f, true))->getJson("$url/$id")->assertForbidden();

        $this->actingAs($this->staff($f, true, [Permission::VIEW_PATIENTS]))->getJson($url)->assertForbidden();
        $reader = $this->staff($f, true, [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_PLANS]);
        $this->actingAs($reader)->getJson("$url/$id")->assertOk()->assertJsonPath('abilities.update', false)->assertJsonPath('abilities.cancel', false);
        $this->postJson($url, $this->data($f))->assertForbidden();
        $this->getJson("$url/options")->assertForbidden();
        $this->putJson("$url/$id", ['notes' => 'x'])->assertForbidden();
        foreach (['propose', 'accept', 'reject', 'start', 'complete', 'cancel'] as $action) {
            $this->patchJson("$url/$id/$action")->assertForbidden();
        }
        $this->postJson("$url/$id/revise")->assertForbidden();

        // Each permission opens only its own action.
        $proposeOnly = $this->staff($f, true, [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_PLANS, Permission::PROPOSE_TREATMENT_PLANS]);
        $this->actingAs($proposeOnly)->patchJson("$url/$id/cancel")->assertForbidden();
        $this->putJson("$url/$id", ['notes' => 'x'])->assertForbidden();
        $this->patchJson("$url/$id/propose")->assertOk();
        $cancelOnly = $this->staff($f, false, [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_PLANS, Permission::CANCEL_TREATMENT_PLANS]);
        $this->actingAs($cancelOnly)->patchJson("$url/$id/accept")->assertForbidden();
        $this->getJson("$url/$id")->assertJsonPath('abilities.cancel', true)->assertJsonPath('abilities.propose', false);

        auth()->logout();
        $this->app['auth']->forgetGuards();
        $this->getJson("$url/$id")->assertUnauthorized();
        $this->assertSame('proposed', DB::table('treatment_plans')->value('status'));
        $this->assertSame($before->plan_no, DB::table('treatment_plans')->value('plan_no'));
    }

    public function test_only_the_primary_dentist_makes_the_dentist_actions(): void
    {
        $f = $this->fixture(51);
        $url = $this->url($f);
        $consent = $this->consent($f);
        $manager = $this->staff($f);
        $dentist = $this->staff($f, true);

        $this->actingAs($manager)->postJson($url, $this->data($f))->assertForbidden();
        $this->assertSame(0, TreatmentPlan::count());
        $id = $this->actingAs($dentist)->make($f, ['consent_id' => $consent]);
        $this->actingAs($manager);
        $this->getJson("$url/$id")->assertOk()->assertJsonPath('abilities.update', false)->assertJsonPath('abilities.propose', false)->assertJsonPath('abilities.cancel', true);
        $this->getJson("$url/options")->assertOk()->assertJsonCount(0, 'dentists');
        $this->putJson("$url/$id", ['notes' => 'x'])->assertForbidden();
        $this->patchJson("$url/$id/propose")->assertForbidden();

        // A manager may record the patient's decision and cancel, but not start, complete or revise.
        $this->actingAs($dentist)->patchJson("$url/$id/propose")->assertOk();
        $this->actingAs($manager)->patchJson("$url/$id/accept")->assertOk();
        foreach (['start', 'complete'] as $action) {
            $this->patchJson("$url/$id/$action")->assertForbidden();
        }
        $this->postJson("$url/$id/revise")->assertForbidden();

        // A second dentist of the same branch is not the primary dentist either.
        $department = DB::table('departments')->where('clinic_id', 51)->value('id');
        $position = DB::table('positions')->where('clinic_id', 51)->value('id');
        $otherUser = $this->staff($f);
        $employee = DB::table('employees')->insertGetId(['clinic_id' => 51, 'employee_no' => 'E-2', 'department_id' => $department, 'position_id' => $position,
            'first_name' => 'Other', 'last_name' => 'Dentist', 'hire_date' => '2026-01-01', 'employment_type' => 'permanent', 'status' => 'active', 'user_id' => $otherUser->id]);
        $type = DB::table('license_types')->where(['country_code' => 'AF', 'code' => 'DDS'])->value('id');
        $second = DB::table('dentists')->insertGetId(['clinic_id' => 51, 'employee_id' => $employee, 'professional_registration_no' => 'DEMO-DENT-X', 'license_country_code' => 'AF',
            'license_type_id' => $type, 'professional_status' => 'active']);
        DB::table('dentist_branch_assignments')->insert(['clinic_id' => 51, 'dentist_id' => $second, 'branch_id' => $f['branch'], 'starts_on' => '2026-01-01', 'status' => 'active']);
        $this->actingAs($otherUser)->patchJson("$url/$id/start")->assertForbidden();
        $this->postJson($url, $this->data($f))->assertForbidden();
        $this->postJson($url, $this->data($f, ['primary_dentist_id' => $second]))->assertCreated();
        // The plan's own dentist can hand a draft to the second dentist.
        $draft = $this->actingAs($dentist)->make($f);
        $this->putJson("$url/$draft", ['primary_dentist_id' => $second])->assertOk();
        $this->putJson("$url/$draft", ['notes' => 'x'])->assertForbidden();
        $this->actingAs($otherUser)->putJson("$url/$draft", ['notes' => 'x'])->assertOk();
    }

    public function test_closed_patients_audit_failures_and_screen_denials(): void
    {
        $f = $this->fixture(51);
        $url = $this->url($f);
        $consent = $this->consent($f);
        $this->actingAs($this->staff($f, true));
        $id = $this->make($f, ['consent_id' => $consent]);
        $this->patchJson("$url/$id/propose")->assertOk();

        DB::unprepared("CREATE TRIGGER fail_plan_audit BEFORE INSERT ON audit_logs WHEN NEW.action='treatment_plan.accepted' BEGIN SELECT RAISE(ABORT,'test'); END");
        $this->patchJson("$url/$id/accept")->assertStatus(500)->assertDontSee('Private plan notes');
        $this->assertSame('proposed', DB::table('treatment_plans')->where('id', $id)->value('status'));
        $this->assertSame(2, DB::table('treatment_plan_events')->count());
        DB::unprepared('DROP TRIGGER fail_plan_audit');
        DB::unprepared("CREATE TRIGGER fail_plan_audit BEFORE INSERT ON audit_logs WHEN NEW.action='treatment_plan.created' BEGIN SELECT RAISE(ABORT,'test'); END");
        $this->postJson($url, $this->data($f))->assertStatus(500);
        $this->assertSame(1, TreatmentPlan::count());
        DB::unprepared('DROP TRIGGER fail_plan_audit');

        // A superseding accept rolls back both plans when the second audit fails.
        $this->patchJson("$url/$id/accept")->assertOk();
        $new = (int) $this->postJson("$url/$id/revise")->assertCreated()->json('id');
        $this->patchJson("$url/$new/propose")->assertOk();
        DB::unprepared("CREATE TRIGGER fail_plan_audit BEFORE INSERT ON audit_logs WHEN NEW.action='treatment_plan.superseded' BEGIN SELECT RAISE(ABORT,'test'); END");
        $this->patchJson("$url/$new/accept")->assertStatus(500);
        $this->assertSame(['accepted', 'proposed'], [DB::table('treatment_plans')->where('id', $id)->value('status'), DB::table('treatment_plans')->where('id', $new)->value('status')]);
        DB::unprepared('DROP TRIGGER fail_plan_audit');

        // A closed patient gets no new plan or move, but an open plan can still be cancelled.
        DB::table('patients')->where('id', $f['patient'])->update(['status' => 'deceased']);
        $this->postJson($url, $this->data($f))->assertStatus(422);
        $this->patchJson("$url/$new/accept")->assertStatus(422);
        $this->putJson("$url/$new", ['notes' => 'x'])->assertStatus(422);
        $this->getJson("$url/$new")->assertJsonPath('abilities.accept', false)->assertJsonPath('abilities.cancel', true);
        $this->patchJson("$url/$new/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
        $this->patchJson("$url/$id/cancel")->assertOk();
    }

    public function test_screen_renders_for_permitted_staff_without_notes_and_denies_everyone_else(): void
    {
        $this->withoutVite();
        $f = $this->fixture(51);
        $other = $this->fixture(52);
        $url = $this->url($f);
        $this->actingAs($this->staff($f, true))->postJson($url, $this->data($f))->assertCreated();

        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->component('clinic/treatment-plans/index')->where('treatmentPlansUrl', $url)->where('base', $url)
            ->where('canCreate', true)->where('plans.total', 1)->where('plans.data.0.plan_no', 'TP-000001')->where('plans.data.0.patient_no', 'PT-000001')
            ->has('dentists', 1)->missing('plans.data.0.notes'));
        $html = $this->get($url)->getContent();
        $this->assertStringNotContainsString('Private plan notes', $html);
        $this->getJson($url)->assertOk()->assertJsonPath('total', 1);

        $reader = $this->staff($f, false, [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_PLANS]);
        $this->actingAs($reader)->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('canCreate', false));
        $noPlans = $this->staff($f, false, [Permission::VIEW_PATIENTS]);
        $this->actingAs($noPlans)->get($url)->assertForbidden()->assertInertia(fn ($page) => $page->component('errors/forbidden'));
        $this->actingAs($this->staff($other))->get($url)->assertForbidden()->assertInertia(fn ($page) => $page->component('errors/forbidden'));
    }
}
