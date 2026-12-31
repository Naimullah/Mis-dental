<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\ClinicServices\ClinicService;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\Diagnoses\Diagnosis;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use Database\Seeders\DiagnosisCodes\DiagnosisCodeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TreatmentPlanItemAccessTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const ALL = [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_PLANS, Permission::CREATE_TREATMENT_PLANS, Permission::UPDATE_TREATMENT_PLANS,
        Permission::PROPOSE_TREATMENT_PLANS, Permission::ACCEPT_TREATMENT_PLANS, Permission::REJECT_TREATMENT_PLANS, Permission::PROGRESS_TREATMENT_PLANS,
        Permission::CANCEL_TREATMENT_PLANS, Permission::REVISE_TREATMENT_PLANS, Permission::VIEW_DIAGNOSES, Permission::VIEW_TREATMENT_PLAN_ITEMS,
        Permission::CREATE_TREATMENT_PLAN_ITEMS, Permission::UPDATE_TREATMENT_PLAN_ITEMS, Permission::PROGRESS_TREATMENT_PLAN_ITEMS, Permission::CANCEL_TREATMENT_PLAN_ITEMS,
        Permission::VIEW_TREATMENT_PLAN_ITEM_TEETH, Permission::CREATE_TREATMENT_PLAN_ITEM_TEETH, Permission::UPDATE_TREATMENT_PLAN_ITEM_TEETH];

    private int $tooth = 0;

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
        $role = DB::table('roles')->insertGetId(['code' => 'tpi_'.$user->id, 'name' => 'Item staff', 'scope' => 'clinic', 'clinic_id' => $f['clinic'], 'is_system' => false]);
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
    private function url(array $f, int $plan): string
    {
        return "/clinics/{$f['clinic']}/branches/{$f['branch']}/treatment-plans/$plan/items";
    }

    /** @param array<string, int> $f */
    private function plansUrl(array $f): string
    {
        return "/clinics/{$f['clinic']}/branches/{$f['branch']}/treatment-plans";
    }

    /** @param array<string, int> $f */
    private function consent(array $f): int
    {
        $version = ConsentTemplateVersion::factory()->forTemplate(ConsentTemplate::factory()->create(['clinic_id' => $f['clinic'], 'consent_type' => 'GENERAL']))->create();

        return DB::table('patient_consents')->insertGetId(['clinic_id' => $f['clinic'], 'patient_id' => $f['patient'], 'template_version_id' => $version->id,
            'consent_status' => 'given', 'lawful_basis' => 'consent', 'captured_by' => $f['user'], 'given_at' => '2026-01-02 09:00:00',
            'signer_name' => 'Demo Signer', 'signer_relationship' => 'self', 'is_guardian' => 0, 'created_at' => '2026-01-02 09:00:00', 'updated_at' => '2026-01-02 09:00:00']);
    }

    /** @param array<string, int> $f */
    private function plan(array $f, ?int $patient = null): int
    {
        return (int) $this->postJson($this->plansUrl($f), ['patient_id' => $patient ?? $f['patient'], 'primary_dentist_id' => $f['dentist'],
            'plan_date' => now()->subDay()->format('Y-m-d'), 'notes' => 'Private plan notes'])->assertCreated()->json('id');
    }

    /** @param array<string, int> $f */
    private function diagnosis(array $f, ?int $patient = null, string $status = 'provisional', ?int $clinic = null): int
    {
        $id = (int) Diagnosis::factory()->state(['clinic_id' => $clinic ?? $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $patient ?? $f['patient'], 'dentist_id' => $f['dentist'],
            'diagnosis_code' => DB::table('diagnosis_codes')->orderBy('code')->value('code'), 'tooth_id' => DB::table('teeth')->orderBy('id')->offset($this->tooth++)->value('id'),
            'created_by' => $f['user']])->create()->id;
        if ($status !== 'provisional') {
            DB::table('diagnoses')->where('id', $id)->update(['status' => $status, 'updated_at' => '2026-12-19 06:00:00']);
        }

        return $id;
    }

    /** @param array<string, int> $f */
    private function service(array $f, bool $active = true): int
    {
        return (int) ClinicService::factory()->create(['clinic_id' => $f['clinic'], 'is_active' => $active])->id;
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function data(int $diagnosis, int $service, array $override = []): array
    {
        return $override + ['diagnosis_id' => $diagnosis, 'clinic_service_id' => $service, 'estimated_fee' => '1500.50', 'currency_code' => 'AFN', 'priority' => 1];
    }

    private function toothId(string $code): int
    {
        return (int) DB::table('teeth')->where('tooth_code', $code)->value('id');
    }

    /** @return list<int> */
    private function links(int $item): array
    {
        return DB::table('treatment_plan_item_teeth')->where('plan_item_id', $item)->orderBy('tooth_id')->pluck('tooth_id')->map(intval(...))->all();
    }

    public function test_item_teeth_are_replaced_as_a_set_audited_by_id_and_copied_to_a_new_version(): void
    {
        $f = $this->fixture(51);
        $consent = $this->consent($f);
        $diagnosis = $this->diagnosis($f);
        $service = $this->service($f);
        $this->actingAs($this->staff($f, true));
        $plan = $this->plan($f);
        $url = $this->url($f, $plan);
        [$a, $b, $c] = [$this->toothId('11'), $this->toothId('12'), $this->toothId('13')];

        $item = $this->postJson($url, $this->data($diagnosis, $service, ['tooth_ids' => [$b, $a]]))->assertCreated()->json('id');
        $this->assertSame([$a, $b], $this->links($item));
        $this->assertSame(1, AuditLog::where('action', 'treatment_plan_item.created')->count());
        $this->assertSame(2, AuditLog::where('action', 'treatment_plan_item_tooth.added')->where('entity_id', (string) $item)->count());

        // A change to the teeth alone is audited as teeth; an unchanged set is harmless.
        $this->putJson("$url/$item/teeth", ['tooth_ids' => [$b, $c]])->assertOk();
        $this->putJson("$url/$item", ['tooth_ids' => [$c, $b]])->assertOk();
        $this->assertSame([$b, $c], $this->links($item));
        $this->assertSame(0, AuditLog::where('action', 'treatment_plan_item.updated')->count());
        $this->assertSame(1, AuditLog::where('action', 'treatment_plan_item_tooth.removed')->count());
        $this->assertSame(3, AuditLog::where('action', 'treatment_plan_item_tooth.added')->count());

        $this->getJson("$url/$item/teeth")->assertOk()->assertJsonPath('data.0.tooth_code', '12')->assertJsonPath('data.1.display_code', '13')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson("$url/$item")->assertOk()->assertJsonPath('teeth_list.0.tooth_id', $b)->assertJsonPath('abilities.teeth', true);
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.tooth_codes', '12,13');
        $options = $this->getJson("$url/options")->assertOk()->assertJsonPath('can_add_teeth', true);
        $this->assertCount(52, $options->json('teeth'));

        // Unknown, repeated, malformed and unexpected input.
        foreach ([['tooth_ids' => [9999]], ['tooth_ids' => [$a, $a]], ['tooth_ids' => ['x']], ['tooth_ids' => $a], [], ['tooth_ids' => [], 'priority' => 2]] as $bad) {
            $this->putJson("$url/$item/teeth", $bad)->assertStatus(422);
        }
        $this->postJson($url, $this->data($diagnosis, $service, ['tooth_ids' => [9999]]))->assertStatus(422)->assertJsonValidationErrors('tooth_ids');
        $this->assertSame(1, DB::table('treatment_plan_items')->count());
        $this->assertSame([$b, $c], $this->links($item));

        // Frozen once the plan leaves draft, and carried to a new version.
        $this->patchJson("{$this->plansUrl($f)}/$plan/propose", ['consent_id' => $consent])->assertOk();
        $this->putJson("$url/$item/teeth", ['tooth_ids' => [$a]])->assertStatus(422);
        $this->getJson("$url/$item")->assertJsonPath('abilities.teeth', false);
        $this->patchJson("{$this->plansUrl($f)}/$plan/accept")->assertOk();
        $next = $this->postJson("{$this->plansUrl($f)}/$plan/revise")->assertSuccessful()->json('id');
        $copy = (int) DB::table('treatment_plan_items')->where('plan_id', $next)->value('id');
        $this->assertSame([$b, $c], $this->links($copy));
        $this->assertSame([$b, $c], $this->links($item));
        $this->assertSame(2, AuditLog::where('action', 'treatment_plan_item_tooth.added')->where('entity_id', (string) $copy)->count());
    }

    public function test_item_tooth_permissions_other_clinics_closed_patients_and_audit_failures(): void
    {
        $f = $this->fixture(51);
        $other = $this->fixture(52);
        $diagnosis = $this->diagnosis($f);
        $service = $this->service($f);
        $dentist = $this->staff($f, true);
        $this->actingAs($dentist);
        $plan = $this->plan($f);
        $url = $this->url($f, $plan);
        [$a, $b] = [$this->toothId('11'), $this->toothId('12')];
        $item = $this->postJson($url, $this->data($diagnosis, $service, ['tooth_ids' => [$a]]))->assertCreated()->json('id');
        $teethCodes = [Permission::VIEW_TREATMENT_PLAN_ITEM_TEETH, Permission::CREATE_TREATMENT_PLAN_ITEM_TEETH, Permission::UPDATE_TREATMENT_PLAN_ITEM_TEETH];
        $role = (int) DB::table('roles')->where('code', 'tpi_'.$dentist->id)->value('id');
        $only = function (array $keep) use ($role, $teethCodes): void {
            foreach ($teethCodes as $code) {
                $id = Permission::where('code', $code)->value('id');
                DB::table('role_permissions')->where(['role_id' => $role, 'permission_id' => $id])->delete();
                if (in_array($code, $keep, true)) {
                    DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $id]);
                }
            }
        };

        $only([]);
        $this->getJson("$url/$item/teeth")->assertForbidden();
        $this->getJson("$url/$item")->assertOk()->assertJsonPath('teeth_list', null)->assertJsonPath('abilities.teeth', false);
        $this->getJson($url)->assertJsonPath('data.0.tooth_codes', null);
        $this->getJson("$url/options")->assertOk()->assertJsonPath('teeth', [])->assertJsonPath('can_add_teeth', false);
        $this->putJson("$url/$item/teeth", ['tooth_ids' => [$a, $b]])->assertForbidden();
        $this->postJson($url, $this->data($diagnosis, $service, ['tooth_ids' => [$a]]))->assertForbidden();

        $only([Permission::VIEW_TREATMENT_PLAN_ITEM_TEETH, Permission::CREATE_TREATMENT_PLAN_ITEM_TEETH]);
        $this->putJson("$url/$item/teeth", ['tooth_ids' => [$b]])->assertForbidden();
        $only([Permission::VIEW_TREATMENT_PLAN_ITEM_TEETH, Permission::UPDATE_TREATMENT_PLAN_ITEM_TEETH]);
        $this->putJson("$url/$item/teeth", ['tooth_ids' => [$a, $b]])->assertForbidden();
        $this->assertSame([$a], $this->links($item));
        $this->assertSame(1, DB::table('treatment_plan_items')->count());
        $only($teethCodes);

        // Tooth permissions alone do not let someone who is not the primary dentist, or another clinic, change them.
        $this->actingAs($this->staff($f, false));
        $this->putJson("$url/$item/teeth", ['tooth_ids' => [$b]])->assertForbidden();
        $this->actingAs($this->staff($other, false));
        $this->getJson("$url/$item/teeth")->assertForbidden();
        $this->putJson("$url/$item/teeth", ['tooth_ids' => [$b]])->assertForbidden();

        $this->actingAs($dentist);
        DB::unprepared("CREATE TRIGGER fail_tooth_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'treatment_plan_item_tooth.added' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        $this->putJson("$url/$item/teeth", ['tooth_ids' => [$b]])->assertStatus(500);
        $this->assertSame([$a], $this->links($item));
        $this->assertSame(0, AuditLog::where('action', 'treatment_plan_item_tooth.removed')->count());
        DB::unprepared('DROP TRIGGER fail_tooth_audit');

        DB::table('patients')->where('id', $f['patient'])->update(['status' => 'deceased']);
        $this->putJson("$url/$item/teeth", ['tooth_ids' => [$b]])->assertStatus(422);
        $this->assertSame([$a], $this->links($item));
    }

    public function test_full_lifecycle_through_the_plan_is_audited_with_history_and_without_fee_or_diagnosis(): void
    {
        $f = $this->fixture(51);
        $consent = $this->consent($f);
        $diagnosis = $this->diagnosis($f);
        $service = $this->service($f);
        $dentist = $this->staff($f, true);
        $desk = $this->staff($f, false, [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_PLANS, Permission::VIEW_TREATMENT_PLAN_ITEMS, Permission::ACCEPT_TREATMENT_PLANS,
            Permission::CANCEL_TREATMENT_PLAN_ITEMS]);
        $this->actingAs($dentist);
        $plan = $this->plan($f);
        $url = $this->url($f, $plan);

        $this->patchJson("{$this->plansUrl($f)}/$plan/propose", ['consent_id' => $consent])->assertStatus(422)->assertJsonValidationErrors('items');
        $first = $this->postJson($url, $this->data($diagnosis, $service))->assertCreated()->assertJsonPath('status', 'proposed')->assertJsonMissingPath('diagnosis_id')->json('id');
        $second = $this->postJson($url, $this->data($diagnosis, $service, ['estimated_fee' => 800, 'priority' => 2]))->assertCreated()->json('id');
        $third = $this->postJson($url, $this->data($diagnosis, $service, ['estimated_fee' => '99.9', 'priority' => 3]))->assertCreated()->json('id');
        $this->putJson("$url/$first", ['estimated_fee' => '1600.25', 'priority' => 4])->assertOk()->assertJsonPath('status', 'proposed');
        $this->putJson("$url/$first", ['priority' => 1])->assertOk();
        $this->patchJson("$url/$third/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
        $this->getJson("$url/$first")->assertJsonPath('diagnosis.id', $diagnosis)->assertJsonPath('abilities.update', true)->assertJsonPath('abilities.complete', false)
            ->assertJsonPath('abilities.cancel', true)->assertJsonCount(1, 'events');
        $this->getJson("{$this->plansUrl($f)}/$plan")->assertJsonPath('item_counts.proposed', 2)->assertJsonPath('item_counts.cancelled', 1)->assertJsonPath('abilities.accept', false);

        $this->patchJson("{$this->plansUrl($f)}/$plan/accept")->assertStatus(422);
        $this->patchJson("{$this->plansUrl($f)}/$plan/propose", ['consent_id' => $consent])->assertOk();
        $this->postJson($url, $this->data($diagnosis, $service))->assertStatus(422);
        $this->putJson("$url/$first", ['priority' => 5])->assertStatus(422);
        $this->actingAs($desk)->patchJson("{$this->plansUrl($f)}/$plan/accept")->assertOk()->assertJsonPath('status', 'accepted');
        $this->assertSame(['accepted', 'accepted', 'cancelled'], DB::table('treatment_plan_items')->where('plan_id', $plan)->orderBy('id')->pluck('status')->all());

        $this->actingAs($dentist);
        $this->patchJson("$url/$first/complete")->assertStatus(422);
        $this->patchJson("{$this->plansUrl($f)}/$plan/start")->assertOk();
        $this->patchJson("$url/$first/complete")->assertOk()->assertJsonPath('status', 'done');
        $this->patchJson("{$this->plansUrl($f)}/$plan/complete")->assertStatus(422)->assertJsonValidationErrors('items');
        $this->actingAs($desk)->patchJson("$url/$second/cancel")->assertOk();
        $this->patchJson("$url/$first/cancel")->assertStatus(422);
        $this->actingAs($dentist)->patchJson("{$this->plansUrl($f)}/$plan/complete")->assertOk()->assertJsonPath('status', 'completed');
        $this->getJson("$url/$first")->assertJsonPath('abilities', ['update' => false, 'teeth' => false, 'complete' => false, 'cancel' => false])->assertJsonCount(3, 'events');
        $this->assertSame([null, 'proposed', 'accepted'], DB::table('treatment_plan_item_events')->where('item_id', $first)->orderBy('id')->pluck('from_status')->all());

        foreach (['created' => 3, 'updated' => 2, 'accepted' => 2, 'completed' => 1, 'cancelled' => 2] as $event => $count) {
            $this->assertSame($count, AuditLog::where('action', 'treatment_plan_item.'.$event)->where('clinic_id', 51)->count(), $event);
        }
        $everything = json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get(), DB::table('treatment_plan_item_events')->get()]);
        foreach (['diagnosis_id', 'Private plan notes'] as $secret) {
            $this->assertStringNotContainsString($secret, $everything);
        }
        // Fees are numbers, so look for them only where values are stored (hashes and ids contain digits).
        $values = json_encode([DB::table('audit_log_changes')->get(), DB::table('treatment_plan_item_events')->get()]);
        foreach (['"1500.5"', '"1500.50"', '"1600.25"', '"99.9"', '"800"'] as $secret) {
            $this->assertStringNotContainsString($secret, $values);
        }
    }

    public function test_plan_moves_carry_their_items_and_a_new_version_copies_the_open_ones(): void
    {
        $f = $this->fixture(51);
        $consent = $this->consent($f);
        $diagnosis = $this->diagnosis($f);
        $service = $this->service($f);
        $this->actingAs($this->staff($f, true));
        $plans = $this->plansUrl($f);

        // Cancelling or rejecting a plan cancels its open items.
        $cancelled = $this->plan($f);
        $this->postJson($this->url($f, $cancelled), $this->data($diagnosis, $service))->assertCreated();
        $this->patchJson("$plans/$cancelled/cancel")->assertOk();
        $this->assertSame(['cancelled'], DB::table('treatment_plan_items')->where('plan_id', $cancelled)->pluck('status')->all());
        $this->assertSame([null, 'proposed'], DB::table('treatment_plan_item_events')->orderBy('id')->pluck('from_status')->all());
        $rejected = $this->plan($f);
        $this->postJson($this->url($f, $rejected), $this->data($diagnosis, $service))->assertCreated();
        $this->patchJson("$plans/$rejected/propose", ['consent_id' => $consent])->assertOk();
        $this->patchJson("$plans/$rejected/reject")->assertOk();
        $this->assertSame(['cancelled'], DB::table('treatment_plan_items')->where('plan_id', $rejected)->pluck('status')->all());
        $this->assertSame(2, AuditLog::where('action', 'treatment_plan_item.cancelled')->count());

        // A plan whose only item was cancelled cannot be accepted or proposed.
        $empty = $this->plan($f);
        $only = (int) $this->postJson($this->url($f, $empty), $this->data($diagnosis, $service))->assertCreated()->json('id');
        $this->patchJson("{$this->url($f, $empty)}/$only/cancel")->assertOk();
        $this->patchJson("$plans/$empty/propose", ['consent_id' => $consent])->assertStatus(422)->assertJsonValidationErrors('items');

        // A running plan with one done, one accepted and one cancelled item: its new version copies only the accepted one.
        $old = $this->plan($f);
        $url = $this->url($f, $old);
        $done = (int) $this->postJson($url, $this->data($diagnosis, $service, ['priority' => 1]))->assertCreated()->json('id');
        $open = (int) $this->postJson($url, $this->data($diagnosis, $service, ['priority' => 2, 'estimated_fee' => '75.5']))->assertCreated()->json('id');
        $gone = (int) $this->postJson($url, $this->data($diagnosis, $service, ['priority' => 3]))->assertCreated()->json('id');
        $this->patchJson("$url/$gone/cancel")->assertOk();
        $this->patchJson("$plans/$old/propose", ['consent_id' => $consent])->assertOk();
        $this->patchJson("$plans/$old/accept")->assertOk();
        $this->patchJson("$plans/$old/start")->assertOk();
        $this->patchJson("$url/$done/complete")->assertOk();

        $new = (int) $this->postJson("$plans/$old/revise")->assertCreated()->json('id');
        $copied = DB::table('treatment_plan_items')->where('plan_id', $new)->get();
        $this->assertCount(1, $copied);
        $this->assertSame(['proposed', 2, 'AFN', $diagnosis, $service], [$copied[0]->status, (int) $copied[0]->priority, $copied[0]->currency_code, (int) $copied[0]->diagnosis_id, (int) $copied[0]->clinic_service_id]);
        $this->assertEquals(75.5, (float) $copied[0]->estimated_fee);
        $this->assertSame(['done', 'accepted', 'cancelled'], DB::table('treatment_plan_items')->where('plan_id', $old)->orderBy('id')->pluck('status')->all());
        $this->assertSame([null], DB::table('treatment_plan_item_events')->where('item_id', $copied[0]->id)->pluck('from_status')->all());

        $this->patchJson("$plans/$new/propose")->assertOk();
        $this->patchJson("$plans/$new/accept")->assertOk();
        $this->assertSame('accepted', DB::table('treatment_plan_items')->where('plan_id', $new)->value('status'));
        $this->assertSame('superseded', DB::table('treatment_plans')->where('id', $old)->value('status'));
        $this->assertSame(['done', 'accepted', 'cancelled'], DB::table('treatment_plan_items')->where('plan_id', $old)->orderBy('id')->pluck('status')->all(), 'a superseded plan keeps its items');
        $this->assertSame($open, (int) DB::table('treatment_plan_items')->where('plan_id', $old)->where('status', 'accepted')->value('id'));
    }

    public function test_rejects_bad_input_unusable_links_and_unexpected_fields(): void
    {
        $f = $this->fixture(51);
        $other = $this->fixture(52);
        $diagnosis = $this->diagnosis($f);
        $service = $this->service($f);
        $this->actingAs($this->staff($f, true));
        $plan = $this->plan($f);
        $url = $this->url($f, $plan);
        $resolved = $this->diagnosis($f, null, 'resolved');
        $voided = $this->diagnosis($f, null, 'entered_in_error');
        $stranger = $this->diagnosis($f, $f['patient2']);
        $otherDiagnosis = $this->diagnosis($other, null, 'provisional', 52);
        $inactive = $this->service($f, false);
        $otherService = $this->service($other);
        DB::table('currencies')->insertOrIgnore(['code' => 'OLD', 'english_name' => 'Old', 'symbol' => null, 'minor_units' => 2, 'is_active' => 0]);

        foreach ([
            ['estimated_fee' => '-1'], ['estimated_fee' => '1.00001'], ['estimated_fee' => 'free'], ['estimated_fee' => '100000000000'], ['estimated_fee' => 12.5], ['estimated_fee' => null],
            ['estimated_fee' => '10.255'], ['currency_code' => 'JPY', 'estimated_fee' => '10.5'], ['currency_code' => 'afn'], ['currency_code' => 'XXX'], ['currency_code' => 'OLD'],
            ['priority' => 0], ['priority' => 100], ['priority' => 'high'], ['priority' => null], ['status' => 'accepted'], ['plan_id' => 1], ['created_by' => 1], ['branch_id' => 1],
            ['diagnosis_id' => $resolved], ['diagnosis_id' => $voided], ['diagnosis_id' => $stranger], ['diagnosis_id' => $otherDiagnosis], ['diagnosis_id' => 99999], ['diagnosis_id' => null],
            ['clinic_service_id' => $inactive], ['clinic_service_id' => $otherService], ['clinic_service_id' => 99999], ['clinic_service_id' => null],
        ] as $bad) {
            $this->postJson($url, $this->data($diagnosis, $service, $bad))->assertStatus(422);
        }
        $this->postJson($url.'?x=1', $this->data($diagnosis, $service))->assertStatus(422);
        $this->assertSame(0, DB::table('treatment_plan_items')->count());

        $this->postJson($url, $this->data($diagnosis, $service, ['currency_code' => 'JPY', 'estimated_fee' => '1500']))->assertCreated();
        $this->postJson($url, $this->data($diagnosis, $service, ['currency_code' => 'AFN']))->assertStatus(422)->assertJsonValidationErrors('currency_code');
        $id = (int) DB::table('treatment_plan_items')->value('id');
        $this->putJson("$url/$id", [])->assertStatus(422);
        $this->putJson("$url/$id", ['diagnosis_id' => $diagnosis])->assertStatus(422);
        $this->putJson("$url/$id", ['plan_id' => 5])->assertStatus(422);
        $this->putJson("$url/$id", ['estimated_fee' => '1500.5'])->assertStatus(422)->assertJsonValidationErrors('estimated_fee');
        $this->putJson("$url/$id", ['clinic_service_id' => $inactive])->assertStatus(422);
        $this->putJson("$url/$id", ['estimated_fee' => '20', 'priority' => 9])->assertOk();
        $this->assertSame([20.0, 9], [(float) DB::table('treatment_plan_items')->value('estimated_fee'), (int) DB::table('treatment_plan_items')->value('priority')]);
        $this->postJson($this->url($f, 99999), $this->data($diagnosis, $service))->assertNotFound();
        $this->putJson("$url/99999", ['priority' => 2])->assertNotFound();
    }

    public function test_listing_search_filters_sorting_pagination_and_options_never_expose_the_diagnosis(): void
    {
        $f = $this->fixture(51);
        $diagnosis = $this->diagnosis($f);
        $filling = ClinicService::factory()->create(['clinic_id' => 51, 'code' => 'FILL-1', 'display_name' => 'Composite filling'])->id;
        $scaling = ClinicService::factory()->create(['clinic_id' => 51, 'code' => 'SCALE-1', 'display_name' => 'Scaling and polish'])->id;
        DB::table('clinic_service_prices')->insert(['clinic_id' => 51, 'clinic_service_id' => $filling, 'currency_code' => 'AFN', 'unit_price' => '1500', 'effective_from' => '2026-01-01',
            'effective_to' => null, 'is_active' => 1]);
        $this->actingAs($this->staff($f, true));
        $plan = $this->plan($f);
        $url = $this->url($f, $plan);
        $a = $this->postJson($url, $this->data($diagnosis, $filling, ['priority' => 2, 'estimated_fee' => '300']))->assertCreated()->json('id');
        $b = $this->postJson($url, $this->data($diagnosis, $scaling, ['priority' => 1, 'estimated_fee' => '900']))->assertCreated()->json('id');
        $c = $this->postJson($url, $this->data($diagnosis, $filling, ['priority' => 3, 'estimated_fee' => '50']))->assertCreated()->json('id');
        $this->patchJson("$url/$c/cancel")->assertOk();

        $list = $this->getJson($url)->assertOk()->assertJsonPath('total', 3)->assertJsonPath('abilities.create', true)->assertJsonMissingPath('data.0.diagnosis_id');
        $this->assertStringNotContainsString('diagnosis', $list->getContent());
        $this->assertSame([$b, $a, $c], array_column($list->json('data'), 'id'));
        $this->assertSame(['SCALE-1', 'Scaling and polish'], [$list->json('data.0.service_code'), $list->json('data.0.service_name')]);
        $this->getJson("$url?q=composite")->assertJsonPath('total', 2);
        $this->getJson("$url?q=scale-1")->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $b);
        $this->getJson("$url?status=cancelled")->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $c);
        $this->getJson("$url?clinic_service_id=$filling&currency_code=AFN")->assertJsonPath('total', 2);
        $this->getJson("$url?sort=estimated_fee&dir=desc")->assertJsonPath('data.0.id', $b);
        $this->getJson("$url?sort=priority&dir=desc&per_page=10")->assertJsonPath('data.0.id', $c);
        $this->getJson("$url?per_page=10&page=2")->assertJsonCount(0, 'data');
        foreach (['per_page=7', 'sort=diagnosis_id', 'status=deleted', 'dir=up', 'currency_code=afn', 'page=0'] as $bad) {
            $this->getJson("$url?$bad")->assertStatus(422);
        }

        $options = $this->getJson("$url/options")->assertOk()->json();
        $this->assertSame([$diagnosis], array_column($options['diagnoses'], 'id'));
        $this->assertContains($filling, array_column($options['services'], 'id'));
        $price = collect($options['services'])->firstWhere('id', $filling)['prices'];
        $this->assertSame([['currency_code' => 'AFN', 'unit_price' => '1500.0000']], array_map(fn ($p) => ['currency_code' => $p['currency_code'], 'unit_price' => number_format((float) $p['unit_price'], 4, '.', '')], $price));
        $this->assertSame('AFN', $options['plan_currency']);
        $this->assertContains('JPY', array_column($options['currencies'], 'code'));
    }

    public function test_other_clinics_branches_and_missing_permissions_cannot_read_change_or_link(): void
    {
        $f = $this->fixture(51);
        $other = $this->fixture(52);
        $diagnosis = $this->diagnosis($f);
        $service = $this->service($f);
        $this->actingAs($this->staff($f, true));
        $plan = $this->plan($f);
        $url = $this->url($f, $plan);
        $item = (int) $this->postJson($url, $this->data($diagnosis, $service))->assertCreated()->json('id');
        $before = DB::table('treatment_plan_items')->first();

        $this->actingAs($this->staff($other, true));
        $foreign = $this->url($other, $plan);
        $this->getJson($foreign)->assertNotFound();
        $this->getJson("$foreign/$item")->assertNotFound();
        $this->getJson("$foreign/options")->assertNotFound();
        $this->postJson($foreign, $this->data($diagnosis, $service))->assertNotFound();
        $this->putJson("$foreign/$item", ['priority' => 5])->assertNotFound();
        foreach (['complete', 'cancel'] as $action) {
            $this->patchJson("$foreign/$item/$action")->assertNotFound();
        }
        $this->getJson("/clinics/51/branches/{$f['branch']}/treatment-plans/$plan/items")->assertForbidden();
        $second = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);
        $this->actingAs($this->staff(['branch' => $second] + $f, true))->getJson("/clinics/51/branches/$second/treatment-plans/$plan/items")->assertNotFound();

        $noItems = $this->staff($f, true, [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_PLANS]);
        $this->actingAs($noItems)->getJson($url)->assertForbidden();
        $reader = $this->staff($f, true, [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_PLANS, Permission::VIEW_TREATMENT_PLAN_ITEMS]);
        $this->actingAs($reader)->getJson("$url/$item")->assertOk()->assertJsonPath('abilities.update', false)->assertJsonPath('abilities.cancel', false)->assertJsonMissingPath('diagnosis');
        $this->getJson($url)->assertJsonPath('abilities.create', false);
        $this->getJson("$url/options")->assertForbidden();
        $this->postJson($url, $this->data($diagnosis, $service))->assertForbidden();
        $this->putJson("$url/$item", ['priority' => 5])->assertForbidden();
        foreach (['complete', 'cancel'] as $action) {
            $this->patchJson("$url/$item/$action")->assertForbidden();
        }

        // Each permission opens only its own action; linking a diagnosis also needs diagnoses view.
        $base = [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_PLANS, Permission::VIEW_TREATMENT_PLAN_ITEMS];
        $creator = $this->staff($f, true, [...$base, Permission::CREATE_TREATMENT_PLAN_ITEMS]);
        $this->actingAs($creator)->putJson("$url/$item", ['priority' => 5])->assertForbidden();
        $this->postJson($url, $this->data($diagnosis, $service))->assertForbidden();
        $withDiagnoses = $this->staff($f, true, [...$base, Permission::CREATE_TREATMENT_PLAN_ITEMS, Permission::VIEW_DIAGNOSES]);
        $this->actingAs($withDiagnoses)->postJson($url, $this->data($diagnosis, $service, ['priority' => 2]))->assertCreated();
        $this->getJson("$url/options")->assertJsonCount(1, 'diagnoses');
        $canceller = $this->staff($f, false, [...$base, Permission::CANCEL_TREATMENT_PLAN_ITEMS]);
        $this->actingAs($canceller)->putJson("$url/$item", ['priority' => 5])->assertForbidden();
        $this->getJson("$url/$item")->assertJsonPath('abilities.cancel', true)->assertJsonMissingPath('diagnosis');

        auth()->logout();
        $this->app['auth']->forgetGuards();
        $this->getJson($url)->assertUnauthorized();
        $this->assertSame($before->estimated_fee, DB::table('treatment_plan_items')->where('id', $item)->value('estimated_fee'));
        $this->assertSame('proposed', DB::table('treatment_plan_items')->where('id', $item)->value('status'));
    }

    public function test_only_the_primary_dentist_adds_edits_and_completes_while_a_manager_may_cancel(): void
    {
        $f = $this->fixture(51);
        $consent = $this->consent($f);
        $diagnosis = $this->diagnosis($f);
        $service = $this->service($f);
        $manager = $this->staff($f);
        $dentist = $this->staff($f, true);
        $this->actingAs($dentist);
        $plan = $this->plan($f);
        $url = $this->url($f, $plan);
        $item = (int) $this->postJson($url, $this->data($diagnosis, $service))->assertCreated()->json('id');

        $this->actingAs($manager);
        $this->postJson($url, $this->data($diagnosis, $service))->assertForbidden();
        $this->putJson("$url/$item", ['priority' => 3])->assertForbidden();
        $this->getJson("$url/$item")->assertJsonPath('abilities.update', false)->assertJsonPath('abilities.cancel', true);
        $this->getJson($url)->assertJsonPath('abilities.create', false);

        $this->actingAs($dentist);
        $this->patchJson("{$this->plansUrl($f)}/$plan/propose", ['consent_id' => $consent])->assertOk();
        $this->patchJson("{$this->plansUrl($f)}/$plan/accept")->assertOk();
        $this->patchJson("{$this->plansUrl($f)}/$plan/start")->assertOk();
        $this->actingAs($manager)->patchJson("$url/$item/complete")->assertForbidden();
        $this->getJson("$url/$item")->assertJsonPath('abilities.complete', false);
        $this->patchJson("$url/$item/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
        $this->patchJson("$url/$item/cancel")->assertStatus(422);
    }

    public function test_closed_patients_and_audit_failures_roll_back(): void
    {
        $f = $this->fixture(51);
        $consent = $this->consent($f);
        $diagnosis = $this->diagnosis($f);
        $service = $this->service($f);
        $this->actingAs($this->staff($f, true));
        $plan = $this->plan($f);
        $url = $this->url($f, $plan);
        $plans = $this->plansUrl($f);

        DB::unprepared("CREATE TRIGGER fail_item_audit BEFORE INSERT ON audit_logs WHEN NEW.action='treatment_plan_item.created' BEGIN SELECT RAISE(ABORT,'test'); END");
        $this->postJson($url, $this->data($diagnosis, $service))->assertStatus(500)->assertDontSee('1500');
        $this->assertSame(0, DB::table('treatment_plan_items')->count());
        $this->assertSame(0, DB::table('treatment_plan_item_events')->count());
        DB::unprepared('DROP TRIGGER fail_item_audit');

        $item = (int) $this->postJson($url, $this->data($diagnosis, $service))->assertCreated()->json('id');
        $this->patchJson("$plans/$plan/propose", ['consent_id' => $consent])->assertOk();
        DB::unprepared("CREATE TRIGGER fail_item_audit BEFORE INSERT ON audit_logs WHEN NEW.action='treatment_plan_item.accepted' BEGIN SELECT RAISE(ABORT,'test'); END");
        $this->patchJson("$plans/$plan/accept")->assertStatus(500);
        $this->assertSame(['proposed', 'proposed'], [DB::table('treatment_plans')->where('id', $plan)->value('status'), DB::table('treatment_plan_items')->where('id', $item)->value('status')]);
        DB::unprepared('DROP TRIGGER fail_item_audit');
        $this->patchJson("$plans/$plan/accept")->assertOk();

        // A closed patient gets no new item or move, but an open item can still be cancelled.
        DB::table('patients')->where('id', $f['patient'])->update(['status' => 'deceased']);
        $this->postJson($url, $this->data($diagnosis, $service))->assertStatus(422);
        $this->patchJson("$plans/$plan/start")->assertStatus(422);
        $this->getJson("$url/$item")->assertJsonPath('abilities.cancel', true)->assertJsonPath('abilities.update', false);
        $this->patchJson("$url/$item/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
    }
}
