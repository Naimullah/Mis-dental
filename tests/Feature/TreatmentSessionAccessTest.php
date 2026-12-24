<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\Permissions\Permission;
use App\Models\TreatmentPlans\TreatmentPlan;
use App\Models\Users\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TreatmentSessionAccessTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const ALL = [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_PLANS, Permission::CANCEL_TREATMENT_PLANS, Permission::PROGRESS_TREATMENT_PLANS,
        Permission::VIEW_TREATMENT_SESSIONS, Permission::CREATE_TREATMENT_SESSIONS, Permission::UPDATE_TREATMENT_SESSIONS, Permission::PROGRESS_TREATMENT_SESSIONS,
        Permission::SIGN_TREATMENT_SESSIONS, Permission::CANCEL_TREATMENT_SESSIONS];

    private int $n = 0;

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
        $role = DB::table('roles')->insertGetId(['code' => 'ts_'.$user->id, 'name' => 'Session staff', 'scope' => 'clinic', 'clinic_id' => $f['clinic'], 'is_system' => false]);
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
        return "/clinics/{$f['clinic']}/branches/{$f['branch']}/treatment-sessions";
    }

    /** @param array<string, int> $f */
    private function plansUrl(array $f): string
    {
        return "/clinics/{$f['clinic']}/branches/{$f['branch']}/treatment-plans";
    }

    /**
     * A plan of the patient moved through the given states (a given consent is attached from the first move on).
     *
     * @param  array<string, int>  $f
     * @param  list<string>  $path
     */
    private function plan(array $f, array $path = ['proposed', 'accepted', 'in_progress'], ?int $patient = null, ?array $other = null): int
    {
        $f = $other ?? $f;
        $patient ??= $f['patient'];
        $version = ConsentTemplateVersion::factory()->forTemplate(ConsentTemplate::factory()->create(['clinic_id' => $f['clinic'], 'consent_type' => 'GENERAL']))->create();
        $consent = DB::table('patient_consents')->insertGetId(['clinic_id' => $f['clinic'], 'patient_id' => $patient, 'template_version_id' => $version->id,
            'consent_status' => 'given', 'lawful_basis' => 'consent', 'captured_by' => $f['user'], 'given_at' => '2026-01-02 09:00:00',
            'signer_name' => 'Demo Signer', 'signer_relationship' => 'self', 'is_guardian' => 0, 'created_at' => '2026-01-02 09:00:00', 'updated_at' => '2026-01-02 09:00:00']);
        $factory = TreatmentPlan::factory()->state(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $patient, 'primary_dentist_id' => $f['dentist'],
            'plan_no' => 'TP-'.str_pad((string) ++$this->n, 6, '0', STR_PAD_LEFT), 'created_by' => $f['user'], 'consent_id' => $path === [] ? null : $consent]);

        return (int) ($path === [] ? $factory : $factory->moved($path, $f['user']))->create()->id;
    }

    /**
     * @param  array<string, int>  $f
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function data(array $f, array $override = []): array
    {
        return $override + ['patient_id' => $f['patient'], 'dentist_id' => $f['dentist']];
    }

    /** @param array<string, int> $f */
    private function arrive(array $f, int $appointment): void
    {
        DB::table('appointments')->where('id', $appointment)->update(['status' => 'arrived', 'updated_at' => '2026-12-19 06:00:00']);
    }

    public function test_full_lifecycle_is_audited_with_history_and_without_notes(): void
    {
        $f = $this->fixture(51);
        $plan = $this->plan($f);
        $appointment = $this->appointment($f);
        $this->arrive($f, $appointment);
        $dentist = $this->staff($f, true);
        $desk = $this->staff($f, false, [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_SESSIONS, Permission::CREATE_TREATMENT_SESSIONS, Permission::UPDATE_TREATMENT_SESSIONS,
            Permission::CANCEL_TREATMENT_SESSIONS, Permission::VIEW_TREATMENT_PLANS]);
        $url = $this->url($f);

        // Reception plans the session; the dentist runs it.
        $this->actingAs($desk);
        $id = $this->postJson($url, $this->data($f, ['plan_id' => $plan, 'appointment_id' => $appointment, 'room_id' => $f['room'], 'clinical_notes' => 'Private session notes']))
            ->assertCreated()->assertJsonPath('status', 'planned')->assertJsonMissingPath('clinical_notes')->json('id');
        $this->putJson("$url/$id", ['clinical_notes' => 'Private session notes edited', 'room_id' => null])->assertOk();
        $this->putJson("$url/$id", ['room_id' => $f['room']])->assertOk();
        $this->patchJson("$url/$id/start")->assertForbidden();

        $this->actingAs($dentist);
        $this->getJson("$url/$id")->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('clinical_notes', 'Private session notes edited')
            ->assertJsonPath('abilities.start', true)->assertJsonPath('abilities.update', true)->assertJsonPath('abilities.sign', true === false)
            ->assertJsonPath('abilities.cancel', true)->assertJsonPath('patient_no', 'PT-000001')->assertJsonCount(1, 'events');
        $this->patchJson("$url/$id/complete")->assertStatus(422);
        $this->patchJson("$url/$id/sign")->assertStatus(422);
        $this->patchJson("$url/$id/start")->assertOk()->assertJsonPath('status', 'in_progress');
        $this->assertNotNull(DB::table('treatment_sessions')->where('id', $id)->value('started_at'));
        $this->putJson("$url/$id", ['clinical_notes' => 'Private session notes running'])->assertOk();
        $this->putJson("$url/$id", ['room_id' => null])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->patchJson("$url/$id/start")->assertStatus(422);
        $this->patchJson("$url/$id/complete")->assertOk()->assertJsonPath('status', 'completed');
        $this->putJson("$url/$id", ['clinical_notes' => 'Private session notes done'])->assertOk();
        $this->getJson("$url/$id")->assertJsonPath('abilities.sign', true)->assertJsonPath('abilities.cancel', false)->assertJsonPath('abilities.update', true);
        $this->patchJson("$url/$id/cancel")->assertStatus(422);
        $this->patchJson("$url/$id/sign")->assertOk()->assertJsonPath('status', 'signed');
        $this->getJson("$url/$id")->assertJsonPath('abilities', ['update' => false, 'start' => false, 'complete' => false, 'sign' => false, 'cancel' => false])->assertJsonCount(4, 'events');
        $this->putJson("$url/$id", ['clinical_notes' => 'changed'])->assertStatus(422);
        $this->patchJson("$url/$id/cancel")->assertStatus(422);
        $this->assertSame('Private session notes done', DB::table('treatment_sessions')->where('id', $id)->value('clinical_notes'));
        $session = DB::table('treatment_sessions')->where('id', $id)->first();
        $this->assertNotNull($session->completed_at);
        $this->assertSame($dentist->id, (int) $session->signed_by);

        foreach (['created' => 1, 'updated' => 4, 'started' => 1, 'completed' => 1, 'signed' => 1] as $event => $count) {
            $this->assertSame($count, AuditLog::where('action', 'treatment_session.'.$event)->where('clinic_id', 51)->count(), $event);
        }
        $everything = json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get(), DB::table('treatment_session_events')->get()]);
        $this->assertStringNotContainsString('Private session notes', $everything);
        $this->assertSame(['planned', 'in_progress', 'completed', 'signed'], DB::table('treatment_session_events')->where('session_id', $id)->orderBy('id')->pluck('to_status')->all());
        $this->assertSame([null, 'planned', 'in_progress', 'completed'], DB::table('treatment_session_events')->where('session_id', $id)->orderBy('id')->pluck('from_status')->all());
        $this->assertSame([$desk->id, $dentist->id, $dentist->id, $dentist->id], DB::table('treatment_session_events')->where('session_id', $id)->orderBy('id')->pluck('actor_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_plan_moves_carry_sessions(): void
    {
        $f = $this->fixture(51);
        $dentist = $this->staff($f, true);
        $this->actingAs($dentist);
        $url = $this->url($f);

        // Cancelling a plan cancels its planned sessions.
        $plan = $this->plan($f, ['proposed', 'accepted']);
        $planned = $this->postJson($url, $this->data($f, ['plan_id' => $plan]))->assertCreated()->json('id');
        $this->getJson("{$this->plansUrl($f)}/$plan")->assertJsonPath('session_counts.planned', 1)->assertJsonPath('abilities.cancel', true);
        $this->patchJson("{$this->plansUrl($f)}/$plan/cancel")->assertOk();
        $this->assertSame('cancelled', DB::table('treatment_sessions')->where('id', $planned)->value('status'));
        $this->assertSame('cancelled', DB::table('treatment_session_events')->where('session_id', $planned)->orderByDesc('id')->value('to_status'));
        $this->assertSame(1, AuditLog::where('action', 'treatment_session.cancelled')->count());

        // A running or completed session blocks cancelling the plan; open sessions block completing it.
        $plan = $this->plan($f);
        $running = $this->postJson($url, $this->data($f, ['plan_id' => $plan]))->assertCreated()->json('id');
        $this->patchJson("$url/$running/start")->assertOk();
        $this->getJson("{$this->plansUrl($f)}/$plan")->assertJsonPath('abilities.cancel', false)->assertJsonPath('abilities.complete', false)->assertJsonPath('session_counts.in_progress', 1);
        $this->patchJson("{$this->plansUrl($f)}/$plan/cancel")->assertStatus(422)->assertJsonValidationErrors('sessions');
        $this->patchJson("{$this->plansUrl($f)}/$plan/complete")->assertStatus(422)->assertJsonValidationErrors('sessions');
        $this->patchJson("$url/$running/complete")->assertOk();
        $this->patchJson("{$this->plansUrl($f)}/$plan/cancel")->assertStatus(422);
        $this->patchJson("$url/$running/sign")->assertOk();
        $this->getJson("{$this->plansUrl($f)}/$plan")->assertJsonPath('abilities.complete', true)->assertJsonPath('abilities.cancel', true);
        $extra = $this->postJson($url, $this->data($f, ['plan_id' => $plan]))->assertCreated()->json('id');
        $this->patchJson("{$this->plansUrl($f)}/$plan/complete")->assertStatus(422)->assertJsonValidationErrors('sessions');
        $this->patchJson("$url/$extra/cancel")->assertOk();
        $this->patchJson("{$this->plansUrl($f)}/$plan/complete")->assertOk()->assertJsonPath('status', 'completed');
        $this->postJson($url, $this->data($f, ['plan_id' => $plan]))->assertStatus(422)->assertJsonValidationErrors('plan_id');
    }

    public function test_rejects_bad_input_unusable_links_and_unexpected_fields(): void
    {
        $f = $this->fixture(51);
        $other = $this->fixture(52, true, 'OTH');
        $dentist = $this->staff($f, true);
        $this->actingAs($dentist);
        $url = $this->url($f);
        $secondBranch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);
        $branchRoom = DB::table('clinic_rooms')->insertGetId(['clinic_id' => 51, 'branch_id' => $secondBranch, 'code' => 'ROOM-02', 'name' => 'Room 2', 'room_type' => 'TREATMENT']);
        $idleRoom = DB::table('clinic_rooms')->insertGetId(['clinic_id' => 51, 'branch_id' => $f['branch'], 'code' => 'ROOM-03', 'name' => 'Room 3', 'room_type' => 'TREATMENT', 'is_active' => 0]);
        $draftPlan = $this->plan($f, []);
        $donePlan = $this->plan($f, ['proposed', 'accepted', 'in_progress', 'completed']);
        $strangerPlan = $this->plan($f, ['proposed', 'accepted'], $f['patient2']);
        $otherPlan = $this->plan($f, ['proposed', 'accepted'], null, $other);
        $appointment = $this->appointment($f);
        $strangerAppointment = $this->appointment($f, 2, ['patient_id' => $f['patient2']]);
        $cancelledAppointment = $this->appointment($f, 3);
        DB::table('appointments')->where('id', $cancelledAppointment)->update(['status' => 'cancelled', 'updated_at' => '2026-12-19 06:00:00']);
        $otherAppointment = $this->appointment($other);

        $this->postJson($url, $this->data($f, ['appointment_id' => $appointment]))->assertCreated();
        foreach ([
            ['dentist_id' => 99999], ['dentist_id' => $other['dentist']], ['dentist_id' => 0], ['dentist_id' => 'x'], ['patient_id' => $f['patient2'], 'plan_id' => $draftPlan],
            ['plan_id' => $draftPlan], ['plan_id' => $donePlan], ['plan_id' => $strangerPlan], ['plan_id' => $otherPlan], ['plan_id' => 99999],
            ['appointment_id' => $appointment], ['appointment_id' => $strangerAppointment], ['appointment_id' => $cancelledAppointment], ['appointment_id' => $otherAppointment], ['appointment_id' => 99999],
            ['room_id' => $branchRoom], ['room_id' => $idleRoom], ['room_id' => $other['room']], ['room_id' => 99999],
            ['clinical_notes' => str_repeat('a', 8001)], ['clinical_notes' => "bad\0text"], ['clinical_notes' => "bell\x07"],
            ['status' => 'signed'], ['clinic_id' => 52], ['branch_id' => 2], ['created_by' => 1], ['started_at' => '2026-12-19 05:00:00'], ['signed_by' => 1], ['unexpected' => 'x'],
        ] as $bad) {
            $this->postJson($url, $this->data($f, $bad))->assertStatus(422);
        }
        $this->postJson($url.'?x=1', $this->data($f))->assertStatus(422);
        // Blank space only means no notes.
        $blank = $this->postJson($url, $this->data($f, ['clinical_notes' => '   ']))->assertCreated()->json('id');
        $this->assertNull(DB::table('treatment_sessions')->where('id', $blank)->value('clinical_notes'));
        DB::table('treatment_sessions')->where('id', $blank)->update(['status' => 'cancelled', 'updated_at' => '2026-12-19 06:00:00']);
        $this->postJson($url, ['dentist_id' => $f['dentist']])->assertStatus(422)->assertJsonValidationErrors('patient_id');
        $this->postJson($url, $this->data($f, ['patient_id' => $other['patient']]))->assertNotFound();
        $this->assertSame(2, DB::table('treatment_sessions')->count());

        // Editing: only the planned fields, only what changes, nothing once finished.
        $id = $this->postJson($url, $this->data($f, ['clinical_notes' => 'Demo note']))->assertCreated()->json('id');
        $this->putJson("$url/$id", [])->assertStatus(422)->assertJsonValidationErrors('treatment_session');
        $this->putJson("$url/$id", ['clinical_notes' => 'Demo note'])->assertStatus(422);
        foreach ([['patient_id' => $f['patient2']], ['status' => 'completed'], ['started_at' => '2026-12-19 05:00:00'], ['plan_id' => $draftPlan], ['dentist_id' => 99999], ['room_id' => $idleRoom]] as $bad) {
            $this->putJson("$url/$id", $bad)->assertStatus(422);
        }
        $this->putJson("$url?x=1", [])->assertStatus(405);
        $this->putJson("$url/$id?x=1", ['clinical_notes' => 'x'])->assertStatus(422);
        $this->putJson("$url/$id", ['clinical_notes' => null, 'plan_id' => null, 'appointment_id' => null, 'room_id' => null])->assertOk();
        $this->assertNull(DB::table('treatment_sessions')->where('id', $id)->value('clinical_notes'));

        // A session starts only with a running plan and an arrived appointment, and only while its dentist is assigned.
        $accepted = $this->plan($f, ['proposed', 'accepted']);
        $second = $this->appointment($f, 4);
        $linked = $this->postJson($url, $this->data($f, ['plan_id' => $accepted, 'appointment_id' => $second]))->assertCreated()->json('id');
        $this->patchJson("$url/$linked/start")->assertStatus(422)->assertJsonValidationErrors('plan_id');
        DB::table('treatment_plans')->where('id', $accepted)->update(['status' => 'in_progress', 'updated_at' => '2026-12-19 06:00:00']);
        $this->patchJson("$url/$linked/start")->assertStatus(422)->assertJsonValidationErrors('appointment_id');
        $this->arrive($f, $second);
        DB::table('dentists')->where('id', $f['dentist'])->update(['professional_status' => 'suspended']);
        $this->patchJson("$url/$linked/start")->assertForbidden();
        DB::table('dentists')->where('id', $f['dentist'])->update(['professional_status' => 'active']);
        $this->patchJson("$url/$linked/start")->assertOk();

        // A cancelled session frees its appointment for a new one.
        $freed = $this->postJson($url, $this->data($f, ['appointment_id' => $appointment]))->assertStatus(422)->assertJsonValidationErrors('appointment_id');
        $first = (int) DB::table('treatment_sessions')->where('appointment_id', $appointment)->value('id');
        $this->patchJson("$url/$first/cancel")->assertOk();
        $this->postJson($url, $this->data($f, ['appointment_id' => $appointment]))->assertCreated();
        $freed->assertStatus(422);
    }

    public function test_listing_search_filters_sort_paging_and_options_without_notes(): void
    {
        $f = $this->fixture(51);
        $dentist = $this->staff($f, true);
        $this->actingAs($dentist);
        $url = $this->url($f);
        $plan = $this->plan($f);
        $ids = [];
        foreach ([[$f['patient'], $plan], [$f['patient'], null], [$f['patient2'], null], [$f['patient2'], null], [$f['patient3'], null]] as [$patient, $planId]) {
            $ids[] = $this->postJson($url, $this->data($f, ['patient_id' => $patient, 'plan_id' => $planId, 'clinical_notes' => 'Private list note']))->assertCreated()->json('id');
        }
        $this->patchJson("$url/{$ids[0]}/start")->assertOk();
        $this->patchJson("$url/{$ids[1]}/cancel")->assertOk();

        $page = $this->getJson($url)->assertOk()->assertJsonPath('total', 5)->assertJsonPath('abilities.create', true)->assertJsonMissingPath('data.0.clinical_notes');
        $this->assertStringNotContainsString('Private list note', $page->getContent());
        $this->getJson("$url?status=planned")->assertJsonPath('total', 3);
        $this->getJson("$url?status=cancelled")->assertJsonPath('total', 1);
        $this->getJson("$url?patient_id={$f['patient2']}")->assertJsonPath('total', 2);
        $this->getJson("$url?plan_id=$plan")->assertJsonPath('total', 1);
        $this->getJson("$url?dentist_id={$f['dentist']}")->assertJsonPath('total', 5);
        $this->getJson("$url?q=PT-000002")->assertJsonPath('total', 2)->assertJsonPath('data.0.patient_no', 'PT-000002');
        $this->getJson("$url?q=zzz")->assertJsonPath('total', 0);
        $this->getJson("$url?from=2099-01-01")->assertJsonPath('total', 0);
        $this->getJson('/clinics/51/branches/'.$f['branch'].'/treatment-sessions?to='.now()->addDay()->format('Y-m-d').'&from='.now()->subDay()->format('Y-m-d'))->assertJsonPath('total', 5);
        $this->getJson("$url?sort=status&dir=asc")->assertJsonPath('data.0.status', 'cancelled');
        $this->getJson("$url?sort=created_at&dir=asc")->assertJsonPath('total', 5);
        $this->getJson("$url?per_page=10&page=1")->assertJsonPath('per_page', 10);
        foreach (['status=bogus', 'sort=clinical_notes', 'dir=up', 'per_page=7', 'page=0', 'from=19-12-2026', 'patient_id=x'] as $bad) {
            $this->getJson("$url?$bad")->assertStatus(422);
        }

        $options = $this->getJson("$url/options?patient_id={$f['patient']}")->assertOk();
        $options->assertJsonPath('plans.0.id', $plan)->assertJsonCount(1, 'dentists')->assertJsonCount(1, 'rooms');
        $this->getJson("$url/options?q=PT-0000")->assertJsonCount(3, 'patients');
        $this->getJson("$url/options?patient_id=99999")->assertOk()->assertJsonPath('plans', []);
    }

    public function test_other_clinics_branches_and_permissions_are_refused(): void
    {
        $f = $this->fixture(51);
        $other = $this->fixture(52, true, 'OTH');
        $dentist = $this->staff($f, true);
        $this->actingAs($dentist);
        $id = $this->postJson($this->url($f), $this->data($f))->assertCreated()->json('id');
        $mine = $this->url($f);
        $theirs = $this->url($other);

        // Another clinic's staff cannot reach the row, whichever route they use.
        $stranger = $this->staff($other, true);
        $this->actingAs($stranger);
        foreach (['get' => "$theirs/$id", 'put' => "$theirs/$id", 'patch' => "$theirs/$id/cancel"] as $verb => $path) {
            $this->{$verb.'Json'}($path, [])->assertNotFound();
        }
        foreach (['get' => $mine, 'post' => $mine] as $verb => $path) {
            $this->{$verb.'Json'}($path, $this->data($f))->assertForbidden();
        }
        $this->getJson("$mine/$id")->assertForbidden();
        $this->getJson("$theirs")->assertOk()->assertJsonPath('total', 0);

        // Each permission opens only its own action; a member without view sees nothing.
        $only = fn (string $permission) => $this->staff($f, true, [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_SESSIONS, Permission::VIEW_TREATMENT_PLANS, $permission]);
        $expect = [Permission::CREATE_TREATMENT_SESSIONS => 'create', Permission::UPDATE_TREATMENT_SESSIONS => 'update', Permission::PROGRESS_TREATMENT_SESSIONS => 'start',
            Permission::SIGN_TREATMENT_SESSIONS => 'sign', Permission::CANCEL_TREATMENT_SESSIONS => 'cancel'];
        foreach ($expect as $permission => $own) {
            $this->actingAs($only($permission));
            foreach (['create' => ['post', $mine, $this->data($f)], 'update' => ['put', "$mine/$id", ['clinical_notes' => 'x']], 'start' => ['patch', "$mine/$id/start", []],
                'sign' => ['patch', "$mine/$id/sign", []], 'cancel' => ['patch', "$mine/$id/cancel", []]] as $action => [$verb, $path, $body]) {
                $response = $this->{$verb.'Json'}($path, $body);
                $action === $own ? $this->assertNotSame(403, $response->status(), $action) : $response->assertForbidden();
                if ($action === 'cancel' || $action === 'update') {
                    $id = (int) DB::table('treatment_sessions')->orderByDesc('id')->value('id');
                }
            }
            $id = (int) $this->actingAs($dentist)->postJson($mine, $this->data($f))->json('id');
        }
        $this->actingAs($this->staff($f, true, [Permission::VIEW_PATIENTS, Permission::CREATE_TREATMENT_SESSIONS]));
        $this->getJson($mine)->assertForbidden();
        $this->postJson($mine, $this->data($f))->assertForbidden();
        $this->actingAs($this->staff($f, true, [Permission::VIEW_TREATMENT_SESSIONS, Permission::CREATE_TREATMENT_SESSIONS]));
        $this->getJson($mine)->assertForbidden();

        // Linking a plan needs plan view.
        $plan = $this->plan($f);
        $this->actingAs($this->staff($f, true, [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_SESSIONS, Permission::CREATE_TREATMENT_SESSIONS]));
        $this->postJson($mine, $this->data($f, ['plan_id' => $plan]))->assertForbidden();
        $this->postJson($mine, $this->data($f))->assertCreated();
        $shown = $this->getJson("$mine/$id")->assertOk();
        $this->assertNull($shown->json('plan_no'));
    }

    public function test_only_the_sessions_dentist_starts_completes_and_signs_and_a_manager_may_cancel(): void
    {
        $f = $this->fixture(51);
        $dentist = $this->staff($f, true);
        $manager = $this->staff($f);
        $url = $this->url($f);
        $this->actingAs($dentist);
        $id = $this->postJson($url, $this->data($f))->assertCreated()->json('id');
        $this->actingAs($manager);
        foreach (['start', 'complete', 'sign'] as $action) {
            $this->patchJson("$url/$id/$action")->assertForbidden();
        }
        $this->getJson("$url/$id")->assertJsonPath('abilities.start', false)->assertJsonPath('abilities.cancel', true)->assertJsonPath('abilities.update', true);
        $this->actingAs($dentist)->patchJson("$url/$id/start")->assertOk();
        $this->actingAs($manager);
        $this->patchJson("$url/$id/complete")->assertForbidden();
        $this->patchJson("$url/$id/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertSame(1, DB::table('treatment_sessions')->whereNotNull('started_at')->where('status', 'cancelled')->count());

        // A dentist who is not the session's dentist is refused, even with every permission.
        $second = $this->staff($f);
        DB::table('employees')->where('employee_no', 'E-1')->update(['user_id' => null]);
        $this->actingAs($second)->patchJson("$url/$id/sign")->assertForbidden();
        $this->actingAs($dentist);
        $other = $this->postJson($url, $this->data($f))->assertCreated()->json('id');
        $this->patchJson("$url/$other/start")->assertForbidden();
    }

    public function test_closed_patients_and_audit_failures(): void
    {
        $f = $this->fixture(51);
        $dentist = $this->staff($f, true);
        $this->actingAs($dentist);
        $url = $this->url($f);
        $id = $this->postJson($url, $this->data($f))->assertCreated()->json('id');

        // An audit failure rolls the move and its history event back.
        DB::unprepared("CREATE TRIGGER fail_session_audit BEFORE INSERT ON audit_logs WHEN NEW.action = 'treatment_session.started' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->patchJson("$url/$id/start");
        } catch (\Throwable) {
            // The failure may surface as an exception or as a 500; the data must be unchanged either way.
        }
        $this->assertSame('planned', DB::table('treatment_sessions')->where('id', $id)->value('status'));
        $this->assertNull(DB::table('treatment_sessions')->where('id', $id)->value('started_at'));
        $this->assertSame(1, DB::table('treatment_session_events')->where('session_id', $id)->count());
        DB::unprepared('DROP TRIGGER fail_session_audit');
        $this->patchJson("$url/$id/start")->assertOk();

        // A deceased patient gets no new session, edit or move, but an open session can still be cancelled.
        $open = $this->postJson($url, $this->data($f, ['patient_id' => $f['patient2']]))->assertCreated()->json('id');
        $running = $this->postJson($url, $this->data($f, ['patient_id' => $f['patient2']]))->assertCreated()->json('id');
        $this->patchJson("$url/$running/start")->assertOk();
        DB::table('patients')->where('id', $f['patient2'])->update(['status' => 'deceased', 'updated_at' => '2026-12-19 06:00:00']);
        $this->putJson("$url/$open", ['clinical_notes' => 'x'])->assertStatus(422)->assertJsonValidationErrors('patient_id');
        $this->patchJson("$url/$open/start")->assertStatus(422)->assertJsonValidationErrors('patient_id');
        $this->patchJson("$url/$running/complete")->assertStatus(422)->assertJsonValidationErrors('patient_id');
        $this->postJson($url, $this->data($f, ['patient_id' => $f['patient2']]))->assertStatus(422)->assertJsonValidationErrors('patient_id');
        $this->getJson("$url/$open")->assertJsonPath('abilities.update', false)->assertJsonPath('abilities.start', false)->assertJsonPath('abilities.cancel', true);
        $this->patchJson("$url/$open/cancel")->assertOk();
        $this->patchJson("$url/$running/cancel")->assertOk();
    }

    public function test_screen_renders_for_permitted_staff_without_notes_and_denies_everyone_else(): void
    {
        $this->withoutVite();
        $f = $this->fixture(51);
        $other = $this->fixture(52);
        $url = $this->url($f);
        $this->actingAs($this->staff($f, true))->postJson($url, $this->data($f, ['clinical_notes' => 'Private session notes']))->assertCreated();

        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
            ->component('clinic/treatment-sessions/index')->where('treatmentSessionsUrl', $url)->where('base', $url)
            ->where('canCreate', true)->where('sessions.total', 1)->where('sessions.data.0.patient_no', 'PT-000001')
            ->has('dentists', 1)->missing('sessions.data.0.clinical_notes'));
        $this->assertStringNotContainsString('Private session notes', $this->get($url)->getContent());
        $this->getJson($url)->assertOk()->assertJsonPath('total', 1);

        $reader = $this->staff($f, false, [Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_SESSIONS]);
        $this->actingAs($reader)->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('canCreate', false));
        $none = $this->staff($f, false, [Permission::VIEW_PATIENTS]);
        $this->actingAs($none)->get($url)->assertForbidden()->assertInertia(fn ($page) => $page->component('errors/forbidden'));
        $this->actingAs($this->staff($other))->get($url)->assertForbidden()->assertInertia(fn ($page) => $page->component('errors/forbidden'));
    }

    public function test_a_session_keeps_its_room_from_being_archived(): void
    {
        $f = $this->fixture(51);
        $user = $this->staff($f, true, [...self::ALL, Permission::ARCHIVE_CLINIC_ROOMS, Permission::VIEW_CLINIC_ROOMS]);
        $this->actingAs($user);
        $id = $this->postJson($this->url($f), $this->data($f, ['room_id' => $f['room']]))->assertCreated()->json('id');
        $room = "/clinics/{$f['clinic']}/branches/{$f['branch']}/rooms/{$f['room']}/archive";

        $this->patchJson($room)->assertStatus(422);
        $this->assertNull(DB::table('clinic_rooms')->where('id', $f['room'])->value('deleted_at'));
        $this->patchJson($this->url($f)."/$id/cancel")->assertOk();
        $this->patchJson($room)->assertStatus(422);
    }
}
