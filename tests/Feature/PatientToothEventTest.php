<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Examinations\Examination;
use App\Models\Patients\PatientToothEvent;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\RolePermissions\RolePermissionMatrixSync;
use Database\Seeders\Patients\DemoPatientToothEventSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PatientToothEventTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const ALL = [Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA,
        Permission::VIEW_PATIENT_TOOTH_EVENTS, Permission::CREATE_PATIENT_TOOTH_EVENTS];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    /**
     * @param  array<string, int>  $f
     * @param  list<string>  $permissions
     */
    private function staff(array $f, bool $examiner = false, array $permissions = self::ALL): User
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 'exam_'.$user->id, 'name' => 'Exam staff', 'scope' => 'clinic', 'clinic_id' => $f['clinic'], 'is_system' => false]);
        foreach ($permissions as $code) {
            $p = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $p->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => $f['user']]);
        if ($examiner) {
            DB::table('employees')->where('clinic_id', $f['clinic'])->where('employee_no', 'E-1')->update(['user_id' => $user->id]);
        }

        return $user;
    }

    /** @param array<string, int> $f */
    private function url(array $f): string
    {
        return "/clinics/{$f['clinic']}/branches/{$f['branch']}/patients/{$f['patient']}/tooth-events";
    }

    /** @param array<string, int> $f */
    private function exam(array $f, int $actor, string $state = 'signed', string $time = '2026-01-02 12:00:00'): Examination
    {
        $factory = Examination::factory()->forBranch($f['clinic'], $f['branch']);
        if ($state !== 'draft') {
            $factory = $factory->$state($actor);
        }

        return $factory->create(['patient_id' => $f['patient'], 'dentist_id' => $f['dentist'], 'created_by' => $actor, 'examined_at' => $time]);
    }

    /** @return array{array<string, int>, User, Examination, array<string, mixed>} */
    private function prepareHistory(): array
    {
        $this->withoutVite();
        $f = $this->fixture(51, true);
        $actor = $this->staff($f, true);
        $this->actingAs($actor);
        $exam = $this->exam($f, $actor->id);
        $labels = ['TEST_A' => 'Fixture A', 'TEST_B' => 'Fixture B'];
        config(['tooth-status-codes.reviewed_labels' => $labels]);
        foreach ($labels as $code => $name) {
            DB::table('tooth_status_codes')->insert(['code' => $code, 'english_name' => $name, 'is_active' => true]);
        }

        return [$f, $actor, $exam, ['examination_id' => $exam->id, 'tooth_status_code' => 'TEST_A',
            'tooth_id' => DB::table('teeth')->where('tooth_code', '11')->sole()->id]];
    }

    public function test_create_derives_clinical_time_and_actor_and_journals_access_without_clinical_details(): void
    {
        [$f, $actor, $exam, $data] = $this->prepareHistory();
        $url = $this->url($f);
        $this->get(dirname($url))->assertOk()->assertInertia(fn ($p) => $p->where('toothEventsUrl', $url));
        $id = $this->postJson($url, $data)->assertCreated()->json('id');
        $this->assertDatabaseHas('patient_tooth_events', $data + ['id' => $id, 'clinic_id' => 51, 'patient_id' => $f['patient'],
            'branch_id' => $f['branch'], 'recorded_by' => $actor->id, 'event_type' => 'examination', 'occurred_at' => '2026-01-02 12:00:00']);
        $this->assertSame(1, AuditLog::where('action', 'patient_tooth_event.created')->where('clinic_id', 51)->count());
        $this->assertStringNotContainsString('TEST_A', json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()], JSON_THROW_ON_ERROR));
        $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->component('clinic/patients/tooth-events')
            ->where('events.data.0.id', $id)->where('events.data.0.number', '11')->has('chart', 52));
        $this->assertDatabaseHas('patient_access_events', ['patient_id' => $f['patient'], 'clinic_id' => 51]);
    }

    public function test_source_approval_tooth_and_request_guards(): void
    {
        [$f, $actor, $exam, $data] = $this->prepareHistory();
        $url = $this->url($f);
        $draft = $this->exam($f, $actor->id, 'draft');
        foreach ([['examination_id' => null], ['procedure_id' => 1], ['examination_id' => $draft->id], ['tooth_id' => 99999],
            ['tooth_status_code' => 'UNKNOWN'], ['recorded_by' => $actor->id], ['occurred_at' => '2026-01-01'], ['clinic_id' => 51]] as $override) {
            $this->postJson($url, $override + $data)->assertUnprocessable();
        }
        config(['tooth-status-codes.reviewed_labels.TEST_A' => 'Other']);
        $this->postJson($url, $data)->assertJsonValidationErrors('tooth_status_code');
        config(['tooth-status-codes.reviewed_labels.TEST_A' => 'Fixture A']);
        DB::table('tooth_status_codes')->where('code', 'TEST_A')->update(['is_active' => false]);
        $this->postJson($url, $data)->assertJsonValidationErrors('tooth_status_code');
        $this->assertDatabaseCount('patient_tooth_events', 0);
    }

    public function test_grants_are_explicit_and_denied_views_are_journalled(): void
    {
        [$f] = $this->prepareHistory();
        DB::table('roles')->insert(['code' => 'history_fixture', 'name' => 'Fixture', 'scope' => 'clinic', 'is_system' => true]);
        $sync = app(RolePermissionMatrixSync::class);
        config(['role-permission-matrix' => ['history_fixture' => ['clinic.patient_tooth_events.*']]]);
        $this->assertSame([], $sync->sync(false, false)['add']);
        config(['role-permission-matrix' => ['history_fixture' => [Permission::VIEW_PATIENT_TOOTH_EVENTS]]]);
        $this->assertSame(['history_fixture:'.Permission::VIEW_PATIENT_TOOTH_EVENTS], $sync->sync(false, false)['add']);

        $viewer = $this->staff($f, false, [Permission::VIEW_PATIENTS, Permission::VIEW_SENSITIVE_PATIENT_DATA]);
        $this->actingAs($viewer)->get(dirname($this->url($f)))->assertInertia(fn ($p) => $p->where('toothEventsUrl', null));
        $this->get($this->url($f))->assertForbidden()->assertInertia(fn ($p) => $p->component('errors/forbidden')
            ->missing('events')->missing('chart'));
        $this->assertDatabaseHas('patient_access_events', ['patient_id' => $f['patient'], 'user_id' => $viewer->id, 'result' => 'denied']);
    }

    public function test_permissions_branch_clinic_and_source_patient_isolation(): void
    {
        [$f, $actor, $exam, $data] = $this->prepareHistory();
        $url = $this->url($f);
        $other = $this->fixture(52, true);
        $foreign = $this->exam($other, $other['user']);
        $second = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);
        $this->postJson($url, $data)->assertCreated();
        $this->postJson($url, ['examination_id' => $foreign->id] + $data)->assertJsonValidationErrors('examination_id');
        $this->postJson($this->url(['patient' => $f['patient2']] + $f), $data)->assertJsonValidationErrors('examination_id');
        $this->get($this->url(['patient' => $f['patient2']] + $f))->assertInertia(fn ($p) => $p->where('events.total', 0));
        $this->getJson($this->url(['patient' => $other['patient']] + $f))->assertNotFound();
        $this->postJson($this->url(['patient' => $other['patient']] + $f), $data)->assertNotFound();
        foreach ([$this->staff($other), $this->staff(['branch' => $second] + $f), $this->staff($f, false, []),
            $this->staff($f, false, [Permission::VIEW_PATIENTS, Permission::VIEW_PATIENT_TOOTH_EVENTS])] as $outsider) {
            $this->actingAs($outsider)->getJson($url)->assertForbidden();
            $this->postJson($url, $data)->assertForbidden();
        }
        $this->actingAs($this->staff($f, false, array_slice(self::ALL, 0, 3)))->get($url)->assertOk();
        $this->postJson($url, $data)->assertForbidden();
        $this->actingAs($this->staff($f))->postJson($url, $data)->assertForbidden();
        $this->assertDatabaseCount('patient_tooth_events', 1);
    }

    public function test_history_and_chart_have_independent_filters_and_deterministic_corrections(): void
    {
        [$f, $actor, $exam, $data] = $this->prepareHistory();
        $url = $this->url($f);
        $this->postJson($url, $data)->assertCreated();
        $amended = $this->exam($f, $actor->id, 'amended');
        $correction = $this->postJson($url, ['examination_id' => $amended->id, 'tooth_status_code' => 'TEST_B'] + $data)->assertCreated()->json('id');
        $earlier = $this->exam($f, $actor->id, 'signed', '2026-01-01 11:59:59');
        $this->postJson($url, ['examination_id' => $earlier->id] + $data)->assertCreated();
        $this->postJson($url, ['tooth_id' => null] + $data)->assertCreated();
        PatientToothEvent::factory()->count(8)->forExamination($exam, 'TEST_A')->create();
        DB::table('tooth_status_codes')->where('code', 'TEST_B')->update(['is_active' => false]);
        $this->get($url.'?page=2')->assertInertia(fn ($p) => $p->where('events.total', 12)->has('events.data', 2));
        $this->get($url.'?source=examination&q=11&sort=oldest')->assertInertia(fn ($p) => $p->where('events.total', 3)
            ->where('events.data.0.examination_id', $earlier->id)->where('events.data.2.tooth_status_code', 'TEST_B'));
        $this->get($url.'?from=2026-01-01&to=2026-01-01&q=test_a')->assertInertia(fn ($p) => $p->where('events.total', 1)
            ->where('chart', fn ($chart) => collect($chart)->pluck('event_id')->filter()->values()->all() === [$correction]));
        $this->get($url.'?source=procedure')->assertInertia(fn ($p) => $p->where('events.total', 0));
        $this->get($url.'?q=%25')->assertInertia(fn ($p) => $p->where('events.total', 0));
        $this->getJson($url.'?from=2026-02-01&to=2026-01-01&source=bogus&sort=bad&page=0')->assertJsonValidationErrors(['to', 'source', 'sort', 'page']);
    }

    public function test_unreviewed_status_cannot_set_the_chart_and_previous_observation_remains(): void
    {
        [$f, , , $data] = $this->prepareHistory();
        $url = $this->url($f);
        $first = $this->postJson($url, $data)->assertCreated()->json('id');
        $this->postJson($url, ['tooth_status_code' => 'TEST_B'] + $data)->assertCreated();
        config(['tooth-status-codes.reviewed_labels' => ['TEST_A' => 'Fixture A', 'TEST_B' => 'Unmatched label']]);
        $this->get($url)->assertInertia(fn ($p) => $p->where('events.total', 2)->where('events.data.0.tooth_status_code', 'TEST_B')
            ->where('chart', fn ($chart) => collect($chart)->pluck('event_id')->filter()->values()->all() === [$first]));
        config(['tooth-status-codes.reviewed_labels' => []]);
        $this->get($url)->assertInertia(fn ($p) => $p->where('events.total', 2)
            ->where('chart', fn ($chart) => collect($chart)->pluck('event_id')->filter()->isEmpty()));
    }

    public function test_no_mutating_routes_and_sql_retains_signed_evidence(): void
    {
        [$f, $actor, $exam, $data] = $this->prepareHistory();
        $url = $this->url($f);
        $id = $this->postJson($url, $data)->assertCreated()->json('id');
        $this->patchJson($url, $data)->assertStatus(405);
        $this->deleteJson($url)->assertStatus(405);
        $this->putJson("$url/$id", $data)->assertNotFound();
        $this->deleteJson("$url/$id")->assertNotFound();
        $row = (array) DB::table('patient_tooth_events')->sole();
        unset($row['id']);
        $changes = [
            fn () => DB::table('patient_tooth_events')->delete(),
            fn () => DB::table('patient_tooth_events')->update(['tooth_id' => null]),
            fn () => DB::statement('INSERT OR REPLACE INTO patient_tooth_events SELECT * FROM patient_tooth_events'),
        ];
        foreach ([['branch_id' => 999], ['clinic_id' => 99], ['patient_id' => $f['patient2']], ['tooth_id' => 9999],
            ['occurred_at' => '2026-01-01 01:23:00'], ['event_type' => 'procedure'], ['examination_id' => null], ['procedure_id' => 2]] as $invalid) {
            $changes[] = fn () => DB::table('patient_tooth_events')->insert($invalid + $row);
        }
        foreach ($changes as $change) {
            try {
                $change();
                $this->fail('Invalid SQL change accepted.');
            } catch (QueryException $error) {
                $this->assertSame('23000', (string) $error->getCode());
            }
        }
        $this->assertDatabaseCount('patient_tooth_events', 1);
    }

    public function test_failed_audit_rolls_back_the_event(): void
    {
        [$f, , , $data] = $this->prepareHistory();
        DB::statement("CREATE TRIGGER fail_event_audit BEFORE INSERT ON audit_logs WHEN NEW.action = 'patient_tooth_event.created' BEGIN SELECT RAISE(ABORT, 'audit failure'); END");
        $this->postJson($this->url($f), $data)->assertStatus(500);
        $this->assertDatabaseCount('patient_tooth_events', 0);
    }

    public function test_demo_requires_review_and_is_idempotent(): void
    {
        $this->seed(DemoPatientToothEventSeeder::class);
        $this->assertDatabaseCount('patient_tooth_events', 0);
        [$f] = $this->prepareHistory();
        DB::table('clinics')->where('id', $f['clinic'])->update(['code' => 'DEMO-KABUL']);
        $this->seed(DemoPatientToothEventSeeder::class);
        $this->seed(DemoPatientToothEventSeeder::class);
        $this->assertDatabaseCount('patient_tooth_events', 1);
    }
}
