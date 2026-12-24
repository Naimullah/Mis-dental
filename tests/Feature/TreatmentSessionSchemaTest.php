<?php

namespace Tests\Feature;

use App\Enums\TreatmentSessionStatus;
use App\Models\TreatmentPlans\TreatmentPlan;
use App\Models\TreatmentPlans\TreatmentSession;
use App\Models\TreatmentPlans\TreatmentSessionEvent;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class TreatmentSessionSchemaTest extends TestCase
{
    use BuildsExaminationFixtures;
    use RefreshDatabase;

    private int $n = 0;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    /**
     * A draft plan of a clinic's patient.
     *
     * @param  array<string, int>  $f
     */
    private function plan(array $f, ?int $patient = null, ?int $branch = null): int
    {
        return (int) TreatmentPlan::factory()->state(['clinic_id' => $f['clinic'], 'branch_id' => $branch ?? $f['branch'], 'patient_id' => $patient ?? $f['patient'],
            'primary_dentist_id' => $f['dentist'], 'plan_no' => 'TP-'.str_pad((string) ++$this->n, 6, '0', STR_PAD_LEFT), 'created_by' => $f['user']])->create()->id;
    }

    /**
     * @param  array<string, int>  $f
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function row(array $f, array $override = []): array
    {
        return $override + ['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'plan_id' => null, 'appointment_id' => null,
            'dentist_id' => $f['dentist'], 'room_id' => null, 'started_at' => null, 'completed_at' => null, 'status' => 'planned', 'clinical_notes' => null,
            'created_by' => $f['user'], 'created_at' => '2026-12-19 04:00:00', 'updated_at' => '2026-12-19 04:00:00', 'signed_at' => null, 'signed_by' => null];
    }

    /**
     * @param  array<string, int>  $f
     * @param  array<string, mixed>  $override
     */
    private function insert(array $f, array $override = []): int
    {
        return DB::table('treatment_sessions')->insertGetId($this->row($f, $override));
    }

    private function reject(callable $write): void
    {
        try {
            $write();
            $this->fail('Expected database constraint rejection.');
        } catch (QueryException $error) {
            $this->assertSame('23000', (string) $error->getCode());
        }
    }

    /** @param array<string, mixed> $values */
    private function set(int $id, array $values): void
    {
        DB::table('treatment_sessions')->where('id', $id)->update($values + ['updated_at' => '2026-12-19 06:00:00']);
    }

    private function sessionStatus(int $id): string
    {
        return (string) DB::table('treatment_sessions')->where('id', $id)->value('status');
    }

    public function test_replay_columns_indexes_factory_and_populated_rollback_refusal(): void
    {
        $migration = require glob(database_path('migrations/*/2026_12_20_120000_create_treatment_sessions_table.php'))[0];
        $migration->down();
        $this->assertFalse(Schema::hasTable('treatment_sessions'));
        $this->assertFalse(Schema::hasTable('treatment_session_events'));
        $migration->up();
        $this->assertSame(['id', 'clinic_id', 'branch_id', 'patient_id', 'plan_id', 'appointment_id', 'dentist_id', 'room_id', 'started_at', 'completed_at', 'status',
            'clinical_notes', 'created_by', 'created_at', 'updated_at', 'signed_at', 'signed_by'], Schema::getColumnListing('treatment_sessions'));
        $this->assertFalse(Schema::hasColumn('treatment_sessions', 'deleted_at'));
        $this->assertSame(['id', 'clinic_id', 'session_id', 'from_status', 'to_status', 'actor_id', 'occurred_at'], Schema::getColumnListing('treatment_session_events'));

        $indexes = collect(DB::select("PRAGMA index_list('treatment_sessions')"))->map(
            fn ($i) => ($i->unique ? 'U:' : '').implode(',', array_column(DB::select("PRAGMA index_info('{$i->name}')"), 'name')))->all();
        foreach (['U:clinic_id,id', 'U:clinic_id,branch_id,id', 'U:clinic_id,patient_id,id', 'U:clinic_id,appointment_id', 'clinic_id', 'clinic_id,branch_id,started_at',
            'clinic_id,branch_id,status', 'clinic_id,patient_id', 'clinic_id,plan_id', 'clinic_id,appointment_id', 'clinic_id,dentist_id', 'clinic_id,room_id', 'created_by', 'signed_by'] as $columns) {
            $this->assertContains($columns, $indexes);
        }

        $f = $this->fixture(51, true);
        $session = TreatmentSession::factory()->state(['clinic_id' => 51, 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'dentist_id' => $f['dentist'],
            'created_by' => $f['user']])->create();
        $this->assertSame(TreatmentSessionStatus::Planned, $session->fresh()->status);
        $this->assertSame(1, TreatmentSessionEvent::where('session_id', $session->id)->count());
        $this->assertArrayNotHasKey('clinical_notes', $session->fresh()->toArray());
        $this->assertSame('Demo session note (fictional).', $session->fresh()->clinical_notes);

        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_invalid_values_and_foreign_links_are_rejected(): void
    {
        $f = $this->fixture(51, true);
        $other = $this->fixture(52, true, 'OTH');
        $secondBranch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);
        $secondRoom = DB::table('clinic_rooms')->insertGetId(['clinic_id' => 51, 'branch_id' => $secondBranch, 'code' => 'ROOM-02', 'name' => 'Room 2', 'room_type' => 'TREATMENT']);
        $plan = $this->plan($f);
        $strangerPlan = $this->plan($f, $f['patient2']);
        $otherPlan = $this->plan($other);
        $branchPlan = $this->plan($f, null, $secondBranch);
        $appointment = $this->appointment($f);
        $otherAppointment = $this->appointment($other);
        $branchAppointment = $this->appointment($f, 2, ['branch_id' => $secondBranch]);

        $this->insert($f);
        $this->insert($f, ['plan_id' => $plan, 'appointment_id' => $appointment, 'room_id' => $f['room'], 'clinical_notes' => "Demo line one\nline two"]);
        $this->insert($f, ['clinical_notes' => str_repeat('a', 8000)]);
        $this->insert($f, ['plan_id' => $plan]);

        foreach ([
            ['status' => 'in_progress', 'started_at' => '2026-12-19 05:00:00'], ['status' => 'completed'], ['status' => 'signed'], ['status' => 'cancelled'],
            ['status' => 'deleted'], ['status' => null],
            ['started_at' => '2026-12-19 05:00:00'], ['completed_at' => '2026-12-19 06:00:00'], ['signed_at' => '2026-12-19 07:00:00'], ['signed_by' => $f['user']],
            ['clinical_notes' => ''], ['clinical_notes' => '   '], ['clinical_notes' => "bad\0text"], ['clinical_notes' => str_repeat('a', 8001)],
            ['created_at' => '2026-12-19T04:00:00Z'], ['updated_at' => '2026-02-30 00:00:00'], ['updated_at' => null], ['created_by' => 99999], ['created_by' => null],
            ['plan_id' => $otherPlan], ['plan_id' => 99999], ['plan_id' => $strangerPlan], ['plan_id' => $branchPlan],
            ['appointment_id' => $otherAppointment], ['appointment_id' => $branchAppointment], ['appointment_id' => 99999],
            ['room_id' => $secondRoom], ['room_id' => 99999], ['room_id' => $other['room']],
            ['dentist_id' => $other['dentist']], ['dentist_id' => 99999], ['dentist_id' => null],
            ['patient_id' => $other['patient']], ['patient_id' => 99999], ['branch_id' => $secondBranch, 'room_id' => $f['room']], ['branch_id' => $other['branch']], ['branch_id' => 99999],
            ['clinic_id' => 52], ['clinic_id' => 99999],
        ] as $bad) {
            $this->reject(fn () => $this->insert($f, $bad));
        }
        $this->assertSame(4, DB::table('treatment_sessions')->count());
        $this->assertSame(0, DB::table('treatment_sessions')->where('status', '!=', 'planned')->count());
    }

    public function test_times_follow_the_state_and_signature_exists_only_when_signed(): void
    {
        $f = $this->fixture(51, true);
        $start = '2026-12-19 05:00:00';
        $end = '2026-12-19 06:00:00';

        $this->insert($f);
        foreach ([
            ['in_progress', ['started_at' => null]], ['in_progress', ['started_at' => $start, 'completed_at' => $end]],
            ['completed', ['started_at' => $start, 'completed_at' => null]], ['completed', ['started_at' => null, 'completed_at' => $end]],
            ['completed', ['started_at' => $end, 'completed_at' => $start]], ['signed', ['started_at' => $start, 'completed_at' => $end, 'signed_at' => null]],
            ['signed', ['started_at' => $start, 'completed_at' => $end, 'signed_at' => $end, 'signed_by' => null]],
            ['in_progress', ['started_at' => $start, 'signed_at' => $end, 'signed_by' => $f['user']]], ['cancelled', ['completed_at' => $end]],
            ['in_progress', ['started_at' => '2026-12-19T05:00:00Z']], ['in_progress', ['started_at' => 5]],
        ] as [$status, $times]) {
            $id = $this->insert($f, ['clinical_notes' => 'row']);
            $this->reject(fn () => $this->set($id, ['status' => $status] + $times));
            $this->assertSame('planned', $this->sessionStatus($id));
        }

        // A session may be cancelled with or without having started.
        $never = $this->insert($f);
        $this->set($never, ['status' => 'cancelled']);
        $started = $this->insert($f);
        $this->set($started, ['status' => 'in_progress', 'started_at' => $start]);
        $this->set($started, ['status' => 'cancelled']);
        $this->assertNotNull(DB::table('treatment_sessions')->where('id', $started)->value('started_at'));
    }

    public function test_status_moves_only_along_the_allowed_path_and_fields_freeze_as_it_goes(): void
    {
        $f = $this->fixture(51, true);
        $plan = $this->plan($f);
        $otherPlan = $this->plan($f);
        $appointment = $this->appointment($f);
        $start = '2026-12-19 05:00:00';
        $end = '2026-12-19 06:00:00';

        // While planned everything the dentist plans may change.
        $id = $this->insert($f, ['clinical_notes' => 'Demo']);
        $this->set($id, ['plan_id' => $plan, 'appointment_id' => $appointment, 'room_id' => $f['room'], 'clinical_notes' => 'Demo changed']);
        $this->set($id, ['plan_id' => $otherPlan, 'appointment_id' => null, 'room_id' => null, 'clinical_notes' => null]);
        foreach ([['clinic_id' => 52], ['branch_id' => 99999], ['patient_id' => $f['patient2']], ['created_by' => 99999], ['created_at' => '2026-12-18 00:00:00'], ['id' => 9999],
            ['status' => 'completed'], ['status' => 'signed'], ['status' => 'bogus'], ['plan_id' => 99999]] as $bad) {
            $this->reject(fn () => $this->set($id, $bad));
        }
        $this->assertSame('planned', $this->sessionStatus($id));

        // Started: the links freeze, the notes stay open and the start time is set once.
        $this->set($id, ['status' => 'in_progress', 'started_at' => $start]);
        $this->set($id, ['clinical_notes' => 'Demo while running']);
        foreach ([['plan_id' => $plan], ['plan_id' => null], ['appointment_id' => $appointment], ['dentist_id' => 99999],
            ['room_id' => $f['room']], ['started_at' => $end], ['started_at' => null], ['status' => 'planned'], ['status' => 'signed'], ['status' => 'bogus']] as $bad) {
            $this->reject(fn () => $this->set($id, $bad));
        }
        $this->set($id, ['status' => 'completed', 'completed_at' => $end]);
        $this->set($id, ['clinical_notes' => 'Demo after completion']);
        foreach ([['completed_at' => $start], ['completed_at' => null], ['status' => 'in_progress'], ['status' => 'planned'], ['status' => 'cancelled'],
            ['signed_at' => $end], ['plan_id' => $plan]] as $bad) {
            $this->reject(fn () => $this->set($id, $bad));
        }

        // Signed is final, notes included.
        $this->set($id, ['status' => 'signed', 'signed_at' => $end, 'signed_by' => $f['user']]);
        foreach ([['clinical_notes' => 'changed'], ['clinical_notes' => null], ['status' => 'completed'], ['status' => 'cancelled'], ['signed_by' => 99999],
            ['updated_at' => '2026-12-19 08:00:00'], ['dentist_id' => $f['dentist']]] as $bad) {
            $this->reject(fn () => $this->set($id, $bad));
        }
        $this->reject(fn () => DB::table('treatment_sessions')->where('id', $id)->update(['clinical_notes' => 'changed']));
        $this->assertSame('signed', $this->sessionStatus($id));

        // Cancelled is final; a skipped step is refused.
        $cancelled = $this->insert($f);
        $this->set($cancelled, ['status' => 'cancelled']);
        foreach (['planned', 'in_progress', 'completed', 'signed'] as $to) {
            $this->reject(fn () => $this->set($cancelled, ['status' => $to]));
        }
        $this->reject(fn () => $this->set($cancelled, ['clinical_notes' => 'changed']));
        $skip = $this->insert($f);
        $this->reject(fn () => $this->set($skip, ['status' => 'completed', 'started_at' => $start, 'completed_at' => $end]));
        $this->reject(fn () => $this->set($skip, ['status' => 'signed', 'started_at' => $start, 'completed_at' => $end, 'signed_at' => $end, 'signed_by' => $f['user']]));

        $this->reject(fn () => DB::table('treatment_sessions')->where('id', $id)->delete());
        $this->reject(fn () => DB::table('treatment_sessions')->delete());
        $this->assertSame(3, DB::table('treatment_sessions')->count());
    }

    public function test_one_open_session_per_appointment(): void
    {
        $f = $this->fixture(51, true);
        $appointment = $this->appointment($f);
        $second = $this->appointment($f, 2);

        $first = $this->insert($f, ['appointment_id' => $appointment]);
        $this->insert($f, ['appointment_id' => $second]);
        $this->insert($f, ['appointment_id' => null]);
        $this->insert($f, ['appointment_id' => null]);
        $this->reject(fn () => $this->insert($f, ['appointment_id' => $appointment]));

        // A cancelled session frees the appointment; a signed one keeps it.
        $this->set($first, ['status' => 'cancelled']);
        $again = $this->insert($f, ['appointment_id' => $appointment]);
        $this->reject(fn () => $this->insert($f, ['appointment_id' => $appointment]));
        $this->set($again, ['status' => 'in_progress', 'started_at' => '2026-12-19 05:00:00']);
        $this->set($again, ['status' => 'completed', 'completed_at' => '2026-12-19 06:00:00']);
        $this->set($again, ['status' => 'signed', 'signed_at' => '2026-12-19 07:00:00', 'signed_by' => $f['user']]);
        $this->reject(fn () => $this->insert($f, ['appointment_id' => $appointment]));
        $this->assertSame(2, DB::table('treatment_sessions')->where('appointment_id', $appointment)->count());
    }

    public function test_history_events_are_ordered_chained_tied_to_their_clinic_and_append_only(): void
    {
        $f = $this->fixture(51, true);
        $other = $this->fixture(52, true, 'OTH');
        $id = $this->insert($f);
        $event = fn (?string $from, string $to, array $o = []): array => $o + ['clinic_id' => 51, 'session_id' => $id, 'from_status' => $from, 'to_status' => $to,
            'actor_id' => $f['user'], 'occurred_at' => '2026-12-19 05:00:00'];
        $insert = fn (array $row) => DB::table('treatment_session_events')->insert($row);

        foreach ([[null, 'in_progress'], ['planned', 'in_progress'], [null, 'planned', ['clinic_id' => 52]], [null, 'planned', ['session_id' => 99999]],
            [null, 'planned', ['actor_id' => 99999]], [null, 'planned', ['occurred_at' => '2026-12-19T05:00:00Z']], [null, 'bogus']] as $bad) {
            $this->reject(fn () => $insert($event(...$bad)));
        }
        $insert($event(null, 'planned'));
        $this->reject(fn () => $insert($event(null, 'planned')));
        $this->reject(fn () => $insert($event('planned', 'completed')));
        $this->reject(fn () => $insert($event('planned', 'signed')));
        $insert($event('planned', 'in_progress'));
        $this->reject(fn () => $insert($event('planned', 'cancelled')));
        $insert($event('in_progress', 'completed'));
        $this->reject(fn () => $insert($event('completed', 'cancelled')));
        $insert($event('completed', 'signed'));
        $this->reject(fn () => $insert($event('signed', 'cancelled')));
        $this->reject(fn () => DB::table('treatment_session_events')->where('session_id', $id)->update(['actor_id' => $other['user']]));
        $this->reject(fn () => DB::table('treatment_session_events')->where('session_id', $id)->delete());
        $this->assertSame(4, DB::table('treatment_session_events')->where('session_id', $id)->count());
    }

    public function test_factory_states_keep_the_same_history_and_enum_rules(): void
    {
        $f = $this->fixture(51, true);
        $plan = $this->plan($f);
        $session = TreatmentSession::factory()->moved(['in_progress', 'completed', 'signed'], $f['user'])->state(['clinic_id' => 51, 'branch_id' => $f['branch'],
            'patient_id' => $f['patient'], 'plan_id' => $plan, 'dentist_id' => $f['dentist'], 'created_by' => $f['user']])->create();
        $fresh = $session->fresh();
        $this->assertSame(TreatmentSessionStatus::Signed, $fresh->status);
        $this->assertNotNull($fresh->started_at);
        $this->assertNotNull($fresh->completed_at);
        $this->assertSame($f['user'], $fresh->signed_by);
        $this->assertSame(['planned', 'in_progress', 'completed', 'signed'],
            TreatmentSessionEvent::where('session_id', $session->id)->orderBy('id')->get()->map(fn ($e) => $e->to_status->value)->all());

        $cancelled = TreatmentSession::factory()->moved(['cancelled'], $f['user'])->state(['clinic_id' => 51, 'branch_id' => $f['branch'], 'patient_id' => $f['patient'],
            'dentist_id' => $f['dentist'], 'created_by' => $f['user']])->create();
        $this->assertSame(TreatmentSessionStatus::Cancelled, $cancelled->fresh()->status);

        $this->assertSame(['planned', 'in_progress', 'completed', 'signed', 'cancelled'], TreatmentSessionStatus::values());
        $this->assertTrue(TreatmentSessionStatus::Planned->canBecome(TreatmentSessionStatus::InProgress));
        $this->assertTrue(TreatmentSessionStatus::InProgress->canBecome(TreatmentSessionStatus::Cancelled));
        $this->assertFalse(TreatmentSessionStatus::Planned->canBecome(TreatmentSessionStatus::Completed));
        $this->assertFalse(TreatmentSessionStatus::Completed->canBecome(TreatmentSessionStatus::Cancelled));
        $this->assertTrue(TreatmentSessionStatus::Signed->isFinal());
        $this->assertTrue(TreatmentSessionStatus::Cancelled->isFinal());
        $this->assertTrue(TreatmentSessionStatus::Completed->isOpen());
        $this->assertFalse(TreatmentSessionStatus::Signed->isOpen());
    }
}
