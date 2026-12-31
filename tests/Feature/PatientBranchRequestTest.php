<?php

namespace Tests\Feature;

use App\Models\Patients\PatientBranchRequest;
use App\Models\Patients\PatientBranchRequestEvent;
use App\Models\Audit\AuditLog;
use App\Services\Audit\AuditTrail;
use App\Models\Permissions\Permission as P;
use App\Models\Users\User;
use Database\Seeders\Patients\DemoPatientBranchRequestSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

final class PatientBranchRequestTest extends TestCase
{
    use BuildsPrescriptionFixtures;

    private const REQUESTS = [
        P::VIEW_PATIENTS, P::VIEW_PATIENT_BRANCH_REQUESTS, P::CREATE_PATIENT_BRANCH_REQUESTS,
        P::UPDATE_PATIENT_BRANCH_REQUESTS, P::REVIEW_PATIENT_BRANCH_REQUESTS,
    ];

    private const ALL = [...self::REQUESTS, P::VIEW_SENSITIVE_PATIENT_DATA, P::GRANT_PATIENT_BRANCH_ACCESS, P::VIEW_PATIENT_BRANCH_REQUEST_EVENTS];

    /** @var array<string, int> */
    private array $f;

    private int $other;

    private User $admin;

    private string $patientNo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->f = $this->fixture(51, true);
        $this->other = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'B2', 'name' => 'Second', 'is_main_branch' => 0, 'status' => 'draft']);
        $this->activate(51);
        DB::table('clinic_settings')->updateOrInsert(['clinic_id' => 51], ['cross_branch_patient_access_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->patientNo = (string) DB::table('patients')->where('id', $this->f['patient'])->value('patient_no');
        $this->admin = $this->member(self::ALL);
        $this->actingAs($this->admin);
    }

    public function test_draft_is_created_edited_and_audited_without_the_reason(): void
    {
        $row = $this->draft(['reason' => 'Private clinical reason']);
        $this->assertSame(['draft', 1, 'Private clinical reason'], [$row->status->value, $row->version, $row->reason]);
        $this->assertNull($row->expires_at);

        $this->put($this->url()."/{$row->id}", $this->data(['purpose' => 'treatment', 'version' => 1, 'patient_no' => null]))->assertSessionHasErrors('patient_no');
        $edit = $this->data(['purpose' => 'treatment', 'version' => 1]);
        unset($edit['patient_no']);
        $this->put($this->url()."/{$row->id}", $edit)->assertSessionHasNoErrors();
        $this->put($this->url()."/{$row->id}", $edit)->assertSessionHasErrors('request');

        $this->assertDatabaseHas('audit_logs', ['action' => 'patient_branch_request.created', 'clinic_id' => 51]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'patient_branch_request.updated', 'clinic_id' => 51]);
        $this->assertDatabaseMissing('audit_log_changes', ['new_value' => 'Private clinical reason']);
        $this->assertDatabaseMissing('audit_log_changes', ['field' => 'reason']);
    }

    public function test_full_flow_issues_a_grant_and_completion_ends_it(): void
    {
        $row = $this->draft();
        $this->move($row, 'submit')->assertSessionHasNoErrors();
        $this->assertSame(14, (int) round(now()->diffInDays($row->fresh()->expires_at)));
        $this->move($row, 'accept', $this->other)->assertSessionHasNoErrors();

        $accepted = $row->fresh();
        $this->assertDatabaseHas('patient_branch_access', ['id' => $accepted->accepted_access_grant_id, 'branch_id' => $this->other,
            'patient_id' => $this->f['patient'], 'grant_basis' => 'referral', 'purpose' => 'referral', 'grant_status' => 'active']);
        $this->assertSame(30, (int) round($accepted->accepted_at->diffInDays($accepted->expires_at)));

        $this->move($row, 'start', $this->other)->assertSessionHasNoErrors();
        $this->move($row, 'complete', $this->other)->assertSessionHasNoErrors();
        $this->assertSame('completed', $row->fresh()->status->value);
        $this->assertDatabaseHas('patient_branch_access', ['id' => $accepted->accepted_access_grant_id, 'grant_status' => 'revoked']);
        foreach (['submitted', 'accepted', 'started', 'completed'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'patient_branch_request.'.$event]);
        }
        $this->assertDatabaseHas('audit_logs', ['action' => 'patient_branch_access.revoked']);
        $this->assertSame($this->f['branch'], (int) DB::table('patients')->where('id', $this->f['patient'])->value('registered_at_branch_id'));
    }

    public function test_cancel_ends_only_the_grant_the_request_issued(): void
    {
        $earlier = DB::table('patient_branch_access')->insertGetId(['clinic_id' => 51, 'patient_id' => $this->f['patient'], 'branch_id' => $this->other,
            'grant_basis' => 'manual_approval', 'purpose' => 'care', 'grant_status' => 'active', 'granted_by' => $this->admin->id,
            'granted_at' => now()->subDay()->utc()->toDateTimeString(), 'expires_at' => now()->addDays(5)->utc()->toDateTimeString()]);
        $row = $this->draft();
        $this->move($row, 'submit');
        $this->move($row, 'accept', $this->other)->assertSessionHasNoErrors();
        $this->assertSame($earlier, $row->fresh()->accepted_access_grant_id);
        $this->move($row, 'cancel')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('patient_branch_access', ['id' => $earlier, 'grant_status' => 'active']);

        DB::table('patient_branch_access')->where('id', $earlier)->update(['grant_status' => 'revoked', 'revoked_by' => $this->admin->id, 'revoked_at' => now()->utc()->toDateTimeString()]);
        $second = $this->draft();
        $this->move($second, 'submit');
        $this->move($second, 'accept', $this->other)->assertSessionHasNoErrors();
        $this->move($second, 'cancel', $this->other)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('patient_branch_access', ['id' => $second->fresh()->accepted_access_grant_id, 'grant_status' => 'revoked']);
    }

    public function test_invalid_moves_and_the_wrong_side_are_rejected(): void
    {
        $row = $this->draft();
        $this->move($row, 'accept', $this->other)->assertNotFound();
        $this->move($row, 'complete')->assertForbidden();
        $this->move($row, 'submit', $this->other)->assertNotFound();
        $this->move($row, 'submit');
        $this->move($row, 'accept')->assertForbidden();
        $this->move($row, 'submit')->assertSessionHasErrors('request');
        $this->move($row, 'start', $this->other)->assertSessionHasErrors('request');
        $this->patch($this->url($this->other)."/{$row->id}/reject", ['version' => 1])->assertSessionHasErrors('request');
        $this->move($row, 'reject', $this->other)->assertSessionHasNoErrors();
        $this->move($row, 'cancel')->assertSessionHasErrors('request');
        $this->assertSame('rejected', $row->fresh()->status->value);
        $this->assertDatabaseCount('patient_branch_access', 0);
    }

    public function test_accepting_needs_grant_permission_at_both_branches(): void
    {
        $row = $this->draft();
        $this->move($row, 'submit');
        $this->actingAs($this->member(self::REQUESTS));
        $this->move($row, 'accept', $this->other)->assertSessionHasErrors('request');
        $this->assertSame('submitted', $row->fresh()->status->value);
        $this->assertDatabaseCount('patient_branch_access', 0);
    }

    public function test_patient_branch_country_setting_and_duplicate_rules(): void
    {
        $this->post($this->url(), $this->data(['patient_no' => 'PT-999999']))->assertSessionHasErrors('patient_no');
        $this->post($this->url(), $this->data(['destination_branch_id' => $this->f['branch']]))->assertSessionHasErrors('destination_branch_id');
        $this->post($this->url(), $this->data(['status' => 'accepted']))->assertSessionHasErrors('status');
        $this->post($this->url(), $this->data(['request_type' => 'loan']))->assertSessionHasErrors('request_type');
        $row = $this->draft();
        $this->post($this->url(), $this->data())->assertSessionHasErrors('destination_branch_id');

        DB::table('clinic_settings')->where('clinic_id', 51)->update(['cross_branch_patient_access_enabled' => false]);
        $this->move($row, 'submit')->assertSessionHasErrors('request');
        DB::table('clinic_settings')->where('clinic_id', 51)->update(['cross_branch_patient_access_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('countries')->insertOrIgnore(['iso2' => 'PK', 'iso3' => 'PAK', 'english_name' => 'Pakistan', 'is_active' => true]);
        DB::table('clinic_branches')->where('id', $this->other)->update(['country_iso2' => 'PK']);
        $this->move($row, 'submit')->assertSessionHasErrors('destination_branch_id');
        $this->assertSame('draft', $row->fresh()->status->value);
    }

    public function test_another_clinic_and_missing_permissions_are_denied(): void
    {
        $row = $this->draft();
        $foreign = $this->fixture(52, true);
        $this->post($this->url(), $this->data(['destination_branch_id' => $foreign['branch']]))->assertSessionHasErrors('destination_branch_id');
        $this->get("/clinics/52/branches/{$foreign['branch']}/branch-requests")->assertForbidden();
        $this->get("/clinics/52/branches/{$this->f['branch']}/branch-requests")->assertNotFound();
        $outsider = $this->staff($foreign, false, self::ALL);
        $this->actingAs($outsider);
        $this->patch("/clinics/52/branches/{$foreign['branch']}/branch-requests/{$row->id}/cancel", ['version' => 1])->assertNotFound();
        $this->get($this->url())->assertForbidden();

        $this->actingAs($this->member([P::VIEW_PATIENTS, P::VIEW_PATIENT_BRANCH_REQUESTS]));
        $this->post($this->url(), $this->data())->assertForbidden();
        $this->move($row, 'cancel')->assertForbidden();
        $this->assertSame('draft', $row->fresh()->status->value);
    }

    public function test_listing_hides_drafts_from_the_destination_and_the_reason_without_sensitive_access(): void
    {
        $row = $this->draft(['reason' => 'Private clinical reason']);
        $this->get($this->url($this->other))->assertInertia(fn (Assert $page) => $page->has('requests.data', 0));
        $this->move($row, 'submit');
        $this->get($this->url($this->other).'?direction=incoming&status=submitted&q=PT-&sort=status&dir=asc&per_page=10')
            ->assertInertia(fn (Assert $page) => $page->has('requests.data', 1)->where('requests.data.0.reason', 'Private clinical reason'));
        $this->get($this->url($this->other).'?direction=outgoing')->assertInertia(fn (Assert $page) => $page->has('requests.data', 0));
        $this->get($this->url().'?status=unknown')->assertSessionHasErrors('status');

        $this->actingAs($this->member(self::REQUESTS));
        $this->get($this->url())->assertInertia(fn (Assert $page) => $page->where('requests.data.0.reason', null)->where('canSeeReason', false));
        $this->post($this->url(), $this->data(['reason' => 'x']))->assertSessionHasErrors('reason');
    }

    public function test_submitted_and_accepted_requests_expire(): void
    {
        $first = $this->draft();
        $this->move($first, 'submit');
        $this->travel(15)->days();
        $this->get($this->url())->assertOk();
        $this->assertSame('expired', $first->fresh()->status->value);
        $this->assertDatabaseHas('audit_logs', ['action' => 'patient_branch_request.expired']);
        $this->travelBack();

        $second = $this->draft();
        $this->move($second, 'submit');
        $this->move($second, 'accept', $this->other)->assertSessionHasNoErrors();
        $this->travel(31)->days();
        $this->move($second, 'start', $this->other)->assertSessionHasErrors('request');
        $this->assertSame('expired', $second->fresh()->status->value);
    }

    public function test_audit_failure_rolls_back_the_request_and_the_grant(): void
    {
        $row = $this->draft();
        $this->move($row, 'submit');
        DB::statement("CREATE TRIGGER fail_branch_request BEFORE INSERT ON audit_logs WHEN NEW.action = 'patient_branch_request.accepted' BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
        $this->move($row, 'accept', $this->other)->assertStatus(500);
        $this->assertSame('submitted', $row->fresh()->status->value);
        $this->assertDatabaseCount('patient_branch_access', 0);
    }

    public function test_database_guards_the_record(): void
    {
        $row = $this->draft();
        $this->move($row, 'submit');
        $foreign = $this->fixture(52, true);
        $base = (array) DB::table('patient_branch_requests')->where('id', $row->id)->first();
        $new = ['id' => null, 'status' => 'draft', 'patient_id' => $this->f['patient2'], 'version' => 1] + $base;
        $change = fn (array $values) => fn () => DB::table('patient_branch_requests')->where('id', $row->id)->update($values + ['version' => 3]);

        foreach ([
            'born submitted' => fn () => DB::table('patient_branch_requests')->insert(['status' => 'submitted'] + $new),
            'another clinic patient' => fn () => DB::table('patient_branch_requests')->insert(['patient_id' => $foreign['patient']] + $new),
            'another clinic branch' => fn () => DB::table('patient_branch_requests')->insert(['destination_branch_id' => $foreign['branch']] + $new),
            'same branch' => fn () => DB::table('patient_branch_requests')->insert(['destination_branch_id' => $this->f['branch']] + $new),
            'edited after submit' => $change(['purpose' => 'treatment']),
            'skipped state' => $change(['status' => 'completed', 'completed_at' => $base['updated_at']]),
            'accepted without grant' => $change(['status' => 'accepted']),
            'stale version' => fn () => DB::table('patient_branch_requests')->where('id', $row->id)->update(['status' => 'cancelled']),
            'deleted' => fn () => DB::table('patient_branch_requests')->delete(),
        ] as $case => $write) {
            try {
                DB::transaction($write);
                $this->fail("Accepted: {$case}");
            } catch (QueryException) {
                $this->assertDatabaseCount('patient_branch_requests', 1);
            }
        }
    }

    public function test_migration_refuses_to_drop_history_and_runs_both_ways_when_empty(): void
    {
        $migration = require database_path('migrations/patients/2026_12_31_236000_create_patient_branch_requests_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('patient_branch_requests'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('patient_branch_requests'));

        $this->draft();
        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_factory_and_demo_seeder_make_drafts_only(): void
    {
        PatientBranchRequest::factory()->create(['clinic_id' => 51, 'patient_id' => $this->f['patient2'], 'source_branch_id' => $this->f['branch'],
            'destination_branch_id' => $this->other, 'requested_by' => $this->admin->id]);
        DB::table('clinics')->where('id', 51)->update(['code' => 'DEMO-KABUL']);
        $this->seed(DemoPatientBranchRequestSeeder::class);
        $this->assertDatabaseCount('patient_branch_requests', 1);

        $foreign = $this->fixture(52, true);
        DB::table('clinic_branches')->insert(['clinic_id' => 52, 'code' => 'B2', 'name' => 'Second', 'is_main_branch' => 0, 'status' => 'draft']);
        $this->activate(52);
        DB::table('clinics')->where('id', 52)->update(['code' => 'DEMO-HERAT']);
        $this->staff($foreign, false, self::ALL);
        $this->seed(DemoPatientBranchRequestSeeder::class);
        $this->seed(DemoPatientBranchRequestSeeder::class);

        $this->assertSame(1, DB::table('patient_branch_requests')->where(['clinic_id' => 52, 'status' => 'draft'])->count());
        $this->assertDatabaseHas('patient_branch_request_events', ['clinic_id' => 52, 'event_type' => 'created']);
        $this->assertDatabaseCount('patient_branch_access', 0);
    }

    public function test_role_matrix_gives_each_role_the_approved_codes(): void
    {
        $matrix = config('role-permission-matrix');
        $codes = array_slice(self::REQUESTS, 1);
        $held = fn (string $role) => array_values(array_filter($codes, fn (string $code) => collect($matrix[$role])->contains(fn (string $pattern) => fnmatch($pattern, $code))));

        $this->assertSame($codes, $held('clinic_admin'));
        $this->assertSame(array_slice($codes, 0, 3), $held('dentist'));
        $this->assertSame([$codes[0]], $held('receptionist'));
        $this->assertSame([$codes[0]], $held('clinic_sub_admin'));
    }

    public function test_history_records_each_transition_once_without_draft_edits_or_sensitive_text(): void
    {
        $row = $this->draft(['reason' => 'Private clinical reason']);
        $edit = $this->data(['version' => 1, 'purpose' => 'treatment']);
        unset($edit['patient_no']);
        $this->put($this->url()."/{$row->id}", $edit)->assertSessionHasNoErrors();
        $this->move($row, 'submit')->assertSessionHasNoErrors();
        foreach (['accept', 'start', 'complete'] as $action) {
            $this->move($row, $action, $this->other)->assertSessionHasNoErrors();
        }
        $events = DB::table('patient_branch_request_events')->orderBy('id')->get();
        $this->assertSame(['created','submitted','accepted','started','completed'], $events->pluck('event_type')->all());
        $this->assertSame([null,'draft','submitted','accepted','in_progress'], $events->pluck('from_status')->all());
        $this->assertSame(['draft','submitted','accepted','in_progress','completed'], $events->pluck('to_status')->all());
        foreach ($events as $event) {
            $this->assertNull($event->reason_code);
            $this->assertSame($this->admin->id, $event->actor_user_id);
            $log = AuditLog::where(['entity_type' => 'patient_branch_request_event', 'entity_id' => $event->id])->sole();
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertSame(51, $log->clinic_id);
            $this->assertSame(['request_id','status'], DB::table('audit_log_changes')->where('audit_log_id', $log->id)
                ->orderBy('field')->pluck('field')->all());
        }
        $url = $this->url()."/{$row->id}/events";
        $this->getJson($url)->assertOk()->assertJsonCount(4, 'data')->assertJsonPath('data.0.event_type', 'completed')
            ->assertJsonPath('partial', false)->assertDontSee('reason_code')->assertDontSee('Private clinical reason')->assertDontSee('patient_id');
        $this->getJson($url.'?event=started&status=in_progress&from=2000-01-01&until=2099-12-31')->assertJsonCount(1, 'data');
        $this->getJson($url.'?page=2')->assertJsonCount(1, 'data')->assertJsonPath('data.0.event_type', 'created');
        $this->getJson($url.'?from=2026-03-01&until=2026-01-01')->assertUnprocessable();
        $this->getJson($url.'?event=unknown')->assertUnprocessable();
    }

    public function test_event_view_requires_branch_parent_and_explicit_history_access(): void
    {
        $row = $this->draft();
        $suffix = "/{$row->id}/events";
        $this->getJson($this->url($this->other).$suffix)->assertNotFound();
        $this->move($row, 'submit');
        $this->getJson($this->url($this->other).$suffix)->assertOk();
        $this->actingAs($this->member(self::REQUESTS))->getJson($this->url().$suffix)->assertForbidden();
        $this->actingAs($this->member([P::VIEW_PATIENTS, P::VIEW_PATIENT_BRANCH_REQUEST_EVENTS]))
            ->getJson($this->url().$suffix)->assertForbidden();
        $foreign = $this->fixture(52, true);
        $this->actingAs($this->staff($foreign, false, self::ALL))->getJson($this->url().$suffix)->assertForbidden();
        $this->getJson("/clinics/52/branches/{$foreign['branch']}/branch-requests".$suffix)->assertNotFound();
        $this->patchJson("/clinics/52/branches/{$foreign['branch']}/branch-requests/{$row->id}/reject", ['version' => 2])->assertNotFound();
        $this->assertDatabaseCount('patient_branch_request_events', 2);
        $this->assertDatabaseCount('patient_branch_access', 0);
    }

    public function test_history_cannot_be_forged_replaced_edited_or_deleted(): void
    {
        $row = $this->draft();
        $url = $this->url()."/{$row->id}/events";
        foreach (['POST','PATCH','PUT','DELETE'] as $method) {
            $this->json($method, $url)->assertMethodNotAllowed();
        }
        $this->fixture(52, true);
        $events = DB::table('patient_branch_request_events');
        $data = (array) $events->first();
        $this->rejected(fn () => $events->update(['event_type' => 'expired']));
        $this->rejected(fn () => $events->delete());
        $this->rejected(fn () => DB::statement('INSERT OR REPLACE INTO patient_branch_request_events SELECT * FROM patient_branch_request_events'));
        unset($data['id']);
        $this->rejected(fn () => $events->insert(['clinic_id' => 52] + $data));
        $this->rejected(fn () => $events->insert($data));
        $this->rejected(fn () => $events->insert(['event_type' => 'accepted', 'to_status' => 'accepted'] + $data));
        $this->assertDatabaseCount('patient_branch_request_events', 1);
    }

    public function test_event_audit_failure_rolls_back_acceptance_and_access_grant(): void
    {
        $row = $this->draft();
        $this->move($row, 'submit');
        DB::statement("CREATE TRIGGER stop_event BEFORE INSERT ON audit_logs WHEN NEW.action = 'patient_branch_request_event.accepted'
            BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
        $this->move($row, 'accept', $this->other)->assertStatus(500);
        $this->assertSame('submitted', $row->fresh()->status->value);
        $this->assertDatabaseCount('patient_branch_request_events', 2);
        $this->assertDatabaseCount('patient_branch_access', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'patient_branch_request.accepted']);
    }

    public function test_automatic_expiry_records_triggering_viewer_without_granting_history_access(): void
    {
        $row = $this->draft();
        $this->move($row, 'submit');
        $this->travel(15)->days();
        $viewer = $this->member([P::VIEW_PATIENTS, P::VIEW_PATIENT_BRANCH_REQUESTS]);
        $this->actingAs($viewer)->get($this->url())->assertOk();
        $this->get($this->url())->assertOk();
        $this->getJson($this->url()."/{$row->id}/events")->assertForbidden();
        $this->assertDatabaseHas('patient_branch_request_events', ['request_id' => $row->id, 'actor_user_id' => $viewer->id,
            'from_status' => 'submitted', 'to_status' => 'expired', 'event_type' => 'expired']);
        $this->assertDatabaseCount('patient_branch_request_events', 3);
    }

    public function test_factory_migration_and_incomplete_earlier_history(): void
    {
        $migration = require database_path('migrations/patients/2026_12_31_236100_create_patient_branch_request_events_table.php');
        $migration->down();
        $migration->up();
        $draft = fn (int $id) => PatientBranchRequest::factory()->create(['clinic_id' => 51, 'patient_id' => $id,
            'source_branch_id' => $this->f['branch'], 'destination_branch_id' => $this->other, 'requested_by' => $this->admin->id]);
        $old = $draft($this->f['patient']);
        $this->move($old, 'cancel')->assertSessionHasNoErrors();
        $this->getJson($this->url()."/{$old->id}/events")->assertJsonPath('partial', true)
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.event_type', 'cancelled');
        $event = PatientBranchRequestEvent::factory()->forDraft($draft($this->f['patient2']))->create();
        $this->assertArrayNotHasKey('reason_code', $event->fresh()->toArray());
        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    private function activate(int $clinic): void
    {
        $entity = DB::table('clinic_legal_entities')->insertGetId(['clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => 'Demo entity',
            'registration_number' => 'DEMO-'.$clinic, 'registration_status' => 'registered', 'registered_at' => '2026-01-01',
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('currencies')->insertOrIgnore(['code' => 'AFN', 'english_name' => 'Afghani', 'minor_units' => 2, 'is_active' => true]);
        DB::table('clinic_branches')->where('clinic_id', $clinic)->update(['legal_entity_id' => $entity, 'country_iso2' => 'AF', 'time_zone' => 'Asia/Kabul',
            'currency_code' => 'AFN', 'default_locale_code' => DB::table('locales')->value('code'), 'status' => 'active']);
    }

    /** @param list<string> $permissions */
    private function member(array $permissions): User
    {
        $user = $this->staff($this->f, false, $permissions);
        $member = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => 51, 'branch_id' => $this->other, 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        DB::table('user_branch_roles')->insert(['membership_id' => $member,
            'role_id' => DB::table('roles')->where('code', 'rx_'.$user->id)->value('id'), 'assigned_by' => $this->f['user']]);

        return $user;
    }

    private function url(?int $branch = null): string
    {
        return '/clinics/51/branches/'.($branch ?? $this->f['branch']).'/branch-requests';
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function data(array $override = []): array
    {
        return $override + ['patient_no' => $this->patientNo, 'destination_branch_id' => $this->other, 'request_type' => 'referral', 'purpose' => 'consultation'];
    }

    /** @param array<string, mixed> $override */
    private function draft(array $override = []): PatientBranchRequest
    {
        $this->post($this->url(), $this->data($override))->assertSessionHasNoErrors();

        return PatientBranchRequest::query()->latest('id')->firstOrFail();
    }

    private function move(PatientBranchRequest $row, string $action, ?int $branch = null): TestResponse
    {
        return $this->patch($this->url($branch)."/{$row->id}/{$action}", ['version' => $row->fresh()->version]);
    }
}
