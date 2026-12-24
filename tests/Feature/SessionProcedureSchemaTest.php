<?php

namespace Tests\Feature;

use App\Enums\SessionProcedureStatus;
use App\Models\ClinicServices\ClinicService;
use App\Models\Diagnoses\Diagnosis;
use App\Models\TreatmentPlans\SessionProcedure;
use App\Models\TreatmentPlans\SessionProcedureEvent;
use App\Models\TreatmentPlans\TreatmentPlan;
use App\Models\TreatmentPlans\TreatmentPlanItem;
use App\Models\TreatmentPlans\TreatmentSession;
use Database\Seeders\DiagnosisCodes\DiagnosisCodeSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class SessionProcedureSchemaTest extends TestCase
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

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DiagnosisCodeSeeder::class);
        foreach ([['AFN', 'Afghani', 2], ['JPY', 'Yen', 0], ['KWD', 'Kuwaiti dinar', 3], ['USD', 'Dollar', 2]] as [$code, $name, $minor]) {
            DB::table('currencies')->insertOrIgnore(['code' => $code, 'english_name' => $name, 'symbol' => null, 'minor_units' => $minor, 'is_active' => 1]);
        }
    }

    /**
     * A plan, an in-progress session of the plan and a service of a clinic's patient.
     *
     * @param  array<string, int>  $f
     * @return array{plan: int, session: int, service: int}
     */
    private function parents(array $f, ?int $patient = null, string $sessionStatus = 'in_progress'): array
    {
        $patient ??= $f['patient'];
        $plan = TreatmentPlan::factory()->state(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $patient, 'primary_dentist_id' => $f['dentist'],
            'plan_no' => 'TP-'.str_pad((string) ++$this->n, 6, '0', STR_PAD_LEFT), 'created_by' => $f['user']])->create();
        $session = TreatmentSession::factory()->state(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $patient, 'dentist_id' => $f['dentist'],
            'plan_id' => $plan->id, 'created_by' => $f['user']])
            ->moved($sessionStatus === 'planned' ? [] : ['in_progress'], $f['user'])->create();
        $service = ClinicService::factory()->create(['clinic_id' => $f['clinic']]);

        return ['plan' => (int) $plan->id, 'session' => (int) $session->id, 'service' => (int) $service->id];
    }

    /**
     * An accepted item of the plan of $p, for its service.
     *
     * @param  array<string, int>  $f
     * @param  array{plan: int, session: int, service: int}  $p
     * @param  array<string, mixed>  $override
     */
    private function item(array $f, array $p, array $override = [], string $status = 'accepted'): int
    {
        $planRow = DB::table('treatment_plans')->where('id', $p['plan'])->first();
        $code = DB::table('diagnosis_codes')->orderBy('code')->value('code');
        $diagnosis = Diagnosis::factory()->state(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $planRow->patient_id, 'dentist_id' => $f['dentist'],
            'diagnosis_code' => $code, 'tooth_id' => DB::table('teeth')->orderBy('id')->offset(++$this->n)->value('id'), 'created_by' => $f['user']])->create();
        $item = TreatmentPlanItem::factory()->state($override + ['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $planRow->patient_id,
            'plan_id' => $p['plan'], 'diagnosis_id' => $diagnosis->id, 'clinic_service_id' => $p['service'], 'estimated_fee' => '1500.00', 'currency_code' => 'AFN',
            'created_by' => $f['user']])->create();
        if ($status !== 'proposed') {
            DB::table('treatment_plan_items')->where('id', $item->id)->update(['status' => $status, 'updated_at' => '2026-12-19 05:00:00']);
        }

        return (int) $item->id;
    }

    /**
     * @param  array<string, int>  $f
     * @param  array{plan: int, session: int, service: int}  $p
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function row(array $f, array $p, array $override = []): array
    {
        return $override + ['clinic_id' => $f['clinic'], 'session_id' => $p['session'], 'plan_item_id' => null, 'clinic_service_id' => $p['service'], 'actual_fee' => '1500.50',
            'currency_code' => 'AFN', 'performed_at' => '2026-12-19 04:00:00', 'status' => 'planned', 'notes' => null, 'created_by' => $f['user'],
            'created_at' => '2026-12-19 04:00:00', 'updated_at' => '2026-12-19 04:00:00', 'signed_at' => null, 'signed_by' => null];
    }

    /**
     * @param  array<string, int>  $f
     * @param  array{plan: int, session: int, service: int}  $p
     * @param  array<string, mixed>  $override
     */
    private function insert(array $f, array $p, array $override = []): int
    {
        return DB::table('session_procedures')->insertGetId($this->row($f, $p, $override));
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
        DB::table('session_procedures')->where('id', $id)->update($values + ['updated_at' => '2026-12-19 06:00:00']);
    }

    private function procedureStatus(int $id): string
    {
        return (string) DB::table('session_procedures')->where('id', $id)->value('status');
    }

    /** @param array<string, mixed> $values */
    private function setSession(int $id, array $values): void
    {
        DB::table('treatment_sessions')->where('id', $id)->update($values + ['updated_at' => '2026-12-19 06:30:00']);
    }

    /** Moves a procedure along the path as the service would, with its signature. */
    private function perform(int $id, array $f): void
    {
        $this->set($id, ['status' => 'performed', 'performed_at' => '2026-12-19 05:10:00']);
    }

    private function sign(int $id, array $f): void
    {
        $this->set($id, ['status' => 'signed', 'signed_at' => '2026-12-19 05:20:00', 'signed_by' => $f['user']]);
    }

    public function test_replay_columns_indexes_factory_and_populated_rollback_refusal(): void
    {
        $migration = require glob(database_path('migrations/*/2026_12_20_130000_create_session_procedures_table.php'))[0];
        $migration->down();
        $this->assertFalse(Schema::hasTable('session_procedures'));
        $this->assertFalse(Schema::hasTable('session_procedure_events'));
        $this->assertSame([], DB::select("SELECT name FROM sqlite_master WHERE type = 'trigger' AND name LIKE 'treatment_sessions_procedures_%'"));
        $migration->up();
        $this->assertSame(['id', 'clinic_id', 'session_id', 'plan_item_id', 'clinic_service_id', 'actual_fee', 'currency_code', 'performed_at', 'status', 'notes',
            'created_by', 'created_at', 'updated_at', 'signed_at', 'signed_by'], Schema::getColumnListing('session_procedures'));
        $this->assertFalse(Schema::hasColumn('session_procedures', 'deleted_at'));
        $this->assertSame(['id', 'clinic_id', 'procedure_id', 'from_status', 'to_status', 'actor_id', 'occurred_at', 'reason'], Schema::getColumnListing('session_procedure_events'));
        $this->assertCount(3, DB::select("SELECT name FROM sqlite_master WHERE type = 'trigger' AND name LIKE 'treatment_sessions_procedures_%'"));

        $indexes = collect(DB::select("PRAGMA index_list('session_procedures')"))->map(
            fn ($i) => ($i->unique ? 'U:' : '').implode(',', array_column(DB::select("PRAGMA index_info('{$i->name}')"), 'name')))->all();
        foreach (['U:clinic_id,id', 'U:clinic_id,session_id,id', 'clinic_id', 'clinic_id,session_id,id', 'clinic_id,plan_item_id', 'clinic_id,clinic_service_id', 'currency_code',
            'created_by', 'signed_by'] as $columns) {
            $this->assertContains($columns, $indexes);
        }

        $f = $this->fixture(51, true);
        $p = $this->parents($f);
        $procedure = SessionProcedure::factory()->state(['clinic_id' => 51, 'session_id' => $p['session'], 'clinic_service_id' => $p['service'], 'created_by' => $f['user']])->create();
        $this->assertSame(SessionProcedureStatus::Planned, $procedure->fresh()->status);
        $this->assertSame(1, SessionProcedureEvent::where('procedure_id', $procedure->id)->count());
        $this->assertArrayNotHasKey('notes', $procedure->fresh()->toArray());
        $this->assertSame('Demo procedure note (fictional).', $procedure->fresh()->notes);
        $this->assertSame('1500.0000', $procedure->fresh()->actual_fee);

        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_invalid_values_and_foreign_links_are_rejected(): void
    {
        $f = $this->fixture(51, true);
        $other = $this->fixture(52, true, 'OTH');
        $p = $this->parents($f);
        $planned = $this->parents($f, null, 'planned');
        $otherParents = $this->parents($other);
        $otherService = ClinicService::factory()->create(['clinic_id' => 52]);
        $otherItem = $this->item($other, $otherParents);

        $this->insert($f, $p);
        $this->insert($f, $p, ['notes' => "Demo line one\nline two", 'actual_fee' => '0']);
        $this->insert($f, $planned, ['notes' => str_repeat('a', 8000), 'actual_fee' => '99999999999.99']);

        foreach ([
            ['status' => 'performed'], ['status' => 'signed'], ['status' => 'entered_in_error'], ['status' => 'deleted'], ['status' => null],
            ['actual_fee' => '-0.01'], ['actual_fee' => 'free'], ['actual_fee' => null], ['actual_fee' => 100000000000],
            ['currency_code' => 'XXX'], ['currency_code' => 'afn'], ['currency_code' => null],
            ['performed_at' => '2026-12-19T04:00:00Z'], ['performed_at' => '2026-02-30 00:00:00'], ['performed_at' => null], ['performed_at' => 5],
            ['notes' => ''], ['notes' => '   '], ['notes' => "bad\0text"], ['notes' => str_repeat('a', 8001)],
            ['signed_at' => '2026-12-19 05:20:00'], ['signed_by' => $f['user']], ['signed_at' => '2026-12-19 05:20:00', 'signed_by' => $f['user']],
            ['created_at' => '2026-12-19T04:00:00Z'], ['updated_at' => null], ['created_by' => 99999], ['created_by' => null],
            ['session_id' => $otherParents['session']], ['session_id' => 99999], ['session_id' => null],
            ['clinic_service_id' => $otherService->id], ['clinic_service_id' => 99999], ['clinic_service_id' => null],
            ['plan_item_id' => $otherItem], ['plan_item_id' => 99999],
            ['clinic_id' => 52], ['clinic_id' => 99999],
        ] as $bad) {
            $this->reject(fn () => $this->insert($f, $p, $bad));
        }
        $this->assertSame(3, DB::table('session_procedures')->count());
        $this->assertSame(0, DB::table('session_procedures')->where('status', '!=', 'planned')->count());
    }

    public function test_the_session_state_controls_what_a_procedure_may_do(): void
    {
        $f = $this->fixture(51, true);
        $p = $this->parents($f, null, 'planned');

        // Added to a planned session, but not performed or signed there.
        $first = $this->insert($f, $p);
        $this->reject(fn () => $this->perform($first, $f));
        $this->setSession($p['session'], ['status' => 'in_progress', 'started_at' => '2026-12-19 05:00:00']);
        $this->perform($first, $f);
        $second = $this->insert($f, $p);

        // The session cannot be completed with a planned procedure, nor signed with an unsigned one, nor cancelled with a live one.
        $this->reject(fn () => $this->setSession($p['session'], ['status' => 'completed', 'completed_at' => '2026-12-19 06:00:00']));
        $this->set($second, ['status' => 'entered_in_error']);
        $this->reject(fn () => $this->setSession($p['session'], ['status' => 'cancelled']));
        $this->setSession($p['session'], ['status' => 'completed', 'completed_at' => '2026-12-19 06:00:00']);
        $this->reject(fn () => $this->setSession($p['session'], ['status' => 'signed', 'signed_at' => '2026-12-19 07:00:00', 'signed_by' => $f['user']]));

        // A completed session takes no new procedure but still lets the performed one be signed, then it can be signed.
        $this->reject(fn () => $this->insert($f, $p));
        $this->sign($first, $f);
        $this->setSession($p['session'], ['status' => 'signed', 'signed_at' => '2026-12-19 07:00:00', 'signed_by' => $f['user']]);

        // A signed session freezes every procedure, even a void or a note.
        $this->reject(fn () => $this->set($first, ['status' => 'entered_in_error']));
        $this->reject(fn () => $this->set($first, ['notes' => 'late']));
        $this->reject(fn () => $this->set($second, ['notes' => 'late']));
        $this->reject(fn () => $this->insert($f, $p));
        $this->assertSame('signed', $this->procedureStatus($first));

        // A cancelled session (all procedures voided first) freezes them too and takes no new one.
        $q = $this->parents($f);
        $voided = $this->insert($f, $q);
        $this->set($voided, ['status' => 'entered_in_error']);
        $this->setSession($q['session'], ['status' => 'cancelled']);
        $this->reject(fn () => $this->insert($f, $q));
        $this->reject(fn () => $this->set($voided, ['notes' => 'late']));
    }

    public function test_a_plan_item_must_fit_the_session_plan_patient_service_and_currency(): void
    {
        $f = $this->fixture(51, true);
        $p = $this->parents($f);
        $accepted = $this->item($f, $p);
        $this->insert($f, $p, ['plan_item_id' => $accepted, 'actual_fee' => '1400.00']);

        $proposed = $this->item($f, $p, [], 'proposed');
        $usd = $this->parents($f);
        $usdItem = $this->item($f, $usd, ['currency_code' => 'USD']);
        $otherPlan = $this->parents($f);
        $itemOfOtherPlan = $this->item($f, $otherPlan);
        $stranger = $this->parents($f, $f['patient2']);
        $itemOfStranger = $this->item($f, $stranger);
        $otherServiceId = ClinicService::factory()->create(['clinic_id' => 51])->id;
        $noPlan = $this->parents($f, null, 'planned');
        DB::table('treatment_sessions')->where('id', $noPlan['session'])->update(['plan_id' => null, 'updated_at' => '2026-12-19 06:00:00']);

        $this->reject(fn () => $this->insert($f, $p, ['plan_item_id' => $proposed]));
        $this->reject(fn () => $this->insert($f, $usd, ['plan_item_id' => $usdItem, 'currency_code' => 'AFN', 'clinic_service_id' => $usd['service']]));
        $this->reject(fn () => $this->insert($f, $p, ['plan_item_id' => $accepted, 'clinic_service_id' => $otherServiceId]));
        $this->reject(fn () => $this->insert($f, $p, ['plan_item_id' => $itemOfOtherPlan, 'clinic_service_id' => $otherPlan['service']]));
        $this->reject(fn () => $this->insert($f, $p, ['plan_item_id' => $itemOfStranger, 'clinic_service_id' => $stranger['service']]));
        $this->reject(fn () => $this->insert($f, $noPlan, ['plan_item_id' => $accepted]));

        // The item may be changed while planned, only to a fitting one, and is fixed after performing.
        $free = $this->insert($f, $p);
        $this->reject(fn () => $this->set($free, ['plan_item_id' => $proposed]));
        $this->set($free, ['plan_item_id' => $accepted]);
        $this->set($free, ['plan_item_id' => null]);
        $this->set($free, ['plan_item_id' => $accepted]);
        $this->perform($free, $f);
        $this->reject(fn () => $this->set($free, ['plan_item_id' => null]));

        // Once the item is done, its procedures stay as they are.
        DB::table('treatment_plan_items')->where('id', $accepted)->update(['status' => 'done', 'updated_at' => '2026-12-19 05:30:00']);
        $this->sign($free, $f);
        $this->assertSame('signed', $this->procedureStatus($free));
    }

    public function test_fee_follows_the_currency_and_a_session_uses_one_currency(): void
    {
        $f = $this->fixture(51, true);
        $p = $this->parents($f);
        $kwd = $this->parents($f);
        $jpy = $this->parents($f);

        $this->insert($f, $kwd, ['currency_code' => 'KWD', 'actual_fee' => '10.125']);
        $this->insert($f, $jpy, ['currency_code' => 'JPY', 'actual_fee' => '1500']);
        $this->insert($f, $p, ['currency_code' => 'AFN', 'actual_fee' => '10.5']);
        $this->reject(fn () => $this->insert($f, $kwd, ['currency_code' => 'KWD', 'actual_fee' => '10.1255']));
        $this->reject(fn () => $this->insert($f, $jpy, ['currency_code' => 'JPY', 'actual_fee' => '1500.5']));
        $this->reject(fn () => $this->insert($f, $p, ['currency_code' => 'AFN', 'actual_fee' => '10.555']));

        // A second currency in the same session is refused, a voided one no longer counts.
        $this->reject(fn () => $this->insert($f, $p, ['currency_code' => 'USD', 'actual_fee' => '10.00']));
        $only = DB::table('session_procedures')->where('session_id', $p['session'])->value('id');
        $second = $this->insert($f, $p, ['currency_code' => 'AFN']);
        $this->reject(fn () => $this->set($second, ['currency_code' => 'USD']));
        $this->set($only, ['status' => 'entered_in_error']);
        $this->set($second, ['status' => 'entered_in_error']);
        $this->insert($f, $p, ['currency_code' => 'USD', 'actual_fee' => '10.00']);

        // The fee and its currency change only while planned and keep the decimals.
        $row = $this->insert($f, $jpy, ['currency_code' => 'JPY', 'actual_fee' => '100']);
        $this->reject(fn () => $this->set($row, ['actual_fee' => '100.5']));
        $this->set($row, ['actual_fee' => '2000']);
        $this->perform($row, $f);
        $this->reject(fn () => $this->set($row, ['actual_fee' => '2500']));
        $this->reject(fn () => $this->set($row, ['currency_code' => 'AFN']));
        $this->reject(fn () => $this->set($row, ['clinic_service_id' => $p['service']]));
    }

    public function test_status_moves_only_along_the_allowed_path_and_fields_freeze_as_it_goes(): void
    {
        $f = $this->fixture(51, true);
        $p = $this->parents($f);
        $id = $this->insert($f, $p, ['notes' => 'Demo']);

        // While planned the notes, fee and service may change; identity may not.
        $this->set($id, ['notes' => 'Demo changed', 'actual_fee' => '99.00']);
        foreach ([['clinic_id' => 52], ['session_id' => 99999], ['created_by' => 99999], ['created_at' => '2026-12-18 00:00:00'], ['id' => 9999],
            ['status' => 'signed'], ['status' => 'bogus'], ['signed_at' => '2026-12-19 05:20:00', 'signed_by' => $f['user']], ['performed_at' => '2026-12-19 05:00:00']] as $bad) {
            $this->reject(fn () => $this->set($id, $bad));
        }
        $this->assertSame('planned', $this->procedureStatus($id));

        // Performed: the performed time is set once, the notes may still change, the content may not.
        $this->perform($id, $f);
        $this->assertSame('2026-12-19 05:10:00', DB::table('session_procedures')->where('id', $id)->value('performed_at'));
        $this->set($id, ['notes' => 'Performed note']);
        foreach ([['status' => 'planned'], ['performed_at' => '2026-12-19 05:15:00'], ['actual_fee' => '5.00'], ['signed_at' => '2026-12-19 05:20:00', 'signed_by' => $f['user']],
            ['status' => 'signed', 'signed_at' => '2026-12-19 05:20:00', 'signed_by' => null], ['status' => 'signed', 'signed_at' => null, 'signed_by' => $f['user']]] as $bad) {
            $this->reject(fn () => $this->set($id, $bad));
        }
        $this->sign($id, $f);

        // Signed: nothing but a void; the signature stays on the voided row, which is then final.
        foreach ([['notes' => 'late'], ['performed_at' => '2026-12-19 05:25:00'], ['actual_fee' => '5.00'], ['signed_at' => '2026-12-19 05:21:00'], ['signed_by' => null],
            ['status' => 'performed'], ['status' => 'planned']] as $bad) {
            $this->reject(fn () => $this->set($id, $bad));
        }
        $this->set($id, ['status' => 'entered_in_error']);
        $this->assertNotNull(DB::table('session_procedures')->where('id', $id)->value('signed_at'));
        foreach ([['status' => 'planned'], ['status' => 'performed'], ['status' => 'signed'], ['notes' => 'late']] as $bad) {
            $this->reject(fn () => $this->set($id, $bad));
        }
        $this->reject(fn () => DB::table('session_procedures')->where('id', $id)->delete());

        // A planned or performed procedure can be voided, and a planned one cannot be signed directly.
        $voidPlanned = $this->insert($f, $p);
        $this->reject(fn () => $this->sign($voidPlanned, $f));
        $this->set($voidPlanned, ['status' => 'entered_in_error']);
        $voidPerformed = $this->insert($f, $p);
        $this->perform($voidPerformed, $f);
        $this->set($voidPerformed, ['status' => 'entered_in_error']);
        $this->assertNull(DB::table('session_procedures')->where('id', $voidPerformed)->value('signed_at'));
        $this->reject(fn () => DB::table('session_procedures')->delete());
    }

    public function test_history_events_are_ordered_chained_reasoned_and_append_only(): void
    {
        $f = $this->fixture(51, true);
        $p = $this->parents($f);
        $id = $this->insert($f, $p);
        $event = fn (?string $from, string $to, array $more = []) => DB::table('session_procedure_events')->insert($more + ['clinic_id' => 51, 'procedure_id' => $id,
            'from_status' => $from, 'to_status' => $to, 'actor_id' => $f['user'], 'occurred_at' => '2026-12-19 05:00:00', 'reason' => null]);

        $this->reject(fn () => $event('performed', 'signed'));
        $event(null, 'planned');
        $this->reject(fn () => $event(null, 'planned'));
        $this->reject(fn () => $event('planned', 'signed'));
        $this->reject(fn () => $event('planned', 'performed', ['reason' => 'why']));
        $event('planned', 'performed');
        $this->reject(fn () => $event('performed', 'entered_in_error'));
        $this->reject(fn () => $event('performed', 'entered_in_error', ['reason' => '   ']));
        $this->reject(fn () => $event('performed', 'entered_in_error', ['reason' => str_repeat('a', 501)]));
        $this->reject(fn () => $event('performed', 'entered_in_error', ['reason' => 'x', 'clinic_id' => 52]));
        $this->reject(fn () => $event('performed', 'signed', ['occurred_at' => '2026-12-19T05:00:00Z']));
        $this->reject(fn () => $event('performed', 'signed', ['actor_id' => 99999]));
        $event('performed', 'entered_in_error', ['reason' => str_repeat('a', 500)]);

        $this->assertSame(3, DB::table('session_procedure_events')->where('procedure_id', $id)->count());
        $this->reject(fn () => DB::table('session_procedure_events')->where('procedure_id', $id)->update(['reason' => 'changed']));
        $this->reject(fn () => DB::table('session_procedure_events')->where('procedure_id', $id)->delete());
        $this->assertArrayNotHasKey('reason', SessionProcedureEvent::first()->toArray());
    }

    public function test_factory_states_keep_the_same_history_and_enum_rules(): void
    {
        $f = $this->fixture(51, true);
        $p = $this->parents($f);
        $make = fn (array $path) => SessionProcedure::factory()->state(['clinic_id' => 51, 'session_id' => $p['session'], 'clinic_service_id' => $p['service'],
            'created_by' => $f['user']])->moved($path, $f['user'])->create();

        $signed = $make(['performed', 'signed']);
        $this->assertSame(SessionProcedureStatus::Signed, $signed->fresh()->status);
        $this->assertSame($f['user'], (int) $signed->fresh()->signed_by);
        $this->assertSame(['planned', 'performed', 'signed'], $signed->events()->get()->map(fn ($e) => $e->to_status->value)->all());

        $voided = $make(['entered_in_error']);
        $this->assertSame(SessionProcedureStatus::EnteredInError, $voided->fresh()->status);
        $this->assertSame('Entered in error (fictional).', DB::table('session_procedure_events')->where('procedure_id', $voided->id)->orderByDesc('id')->value('reason'));

        $this->assertSame(['planned', 'performed', 'signed', 'entered_in_error'], SessionProcedureStatus::values());
        $this->assertTrue(SessionProcedureStatus::Signed->canBecome(SessionProcedureStatus::EnteredInError));
        $this->assertFalse(SessionProcedureStatus::Signed->canBecome(SessionProcedureStatus::Performed));
        $this->assertTrue(SessionProcedureStatus::EnteredInError->isFinal());
        $this->assertFalse(SessionProcedureStatus::EnteredInError->isLive());
        $this->assertTrue(SessionProcedureStatus::Planned->isLive());
    }
}
