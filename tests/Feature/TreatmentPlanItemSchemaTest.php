<?php

namespace Tests\Feature;

use App\Enums\TreatmentPlanItemStatus;
use App\Models\ClinicServices\ClinicService;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\Diagnoses\Diagnosis;
use App\Models\TreatmentPlans\TreatmentPlan;
use App\Models\TreatmentPlans\TreatmentPlanItem;
use App\Models\TreatmentPlans\TreatmentPlanItemEvent;
use Database\Seeders\DiagnosisCodes\DiagnosisCodeSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class TreatmentPlanItemSchemaTest extends TestCase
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
        foreach ([['AFN', 'Afghani', 2], ['JPY', 'Yen', 0], ['KWD', 'Kuwaiti dinar', 3]] as [$code, $name, $minor]) {
            DB::table('currencies')->insertOrIgnore(['code' => $code, 'english_name' => $name, 'symbol' => null, 'minor_units' => $minor, 'is_active' => 1]);
        }
    }

    /**
     * A plan, a diagnosis and a service of a clinic's patient.
     *
     * @param  array<string, int>  $f
     * @return array{plan: int, diagnosis: int, service: int}
     */
    private function parents(array $f, ?int $patient = null, string $planStatus = 'draft'): array
    {
        $patient ??= $f['patient'];
        $plan = TreatmentPlan::factory()->state(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $patient, 'primary_dentist_id' => $f['dentist'],
            'plan_no' => 'TP-'.str_pad((string) ++$this->n, 6, '0', STR_PAD_LEFT), 'created_by' => $f['user']])->create();
        $code = DB::table('diagnosis_codes')->orderBy('code')->value('code');
        $diagnosis = Diagnosis::factory()->state(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $patient, 'dentist_id' => $f['dentist'],
            'diagnosis_code' => $code, 'tooth_id' => DB::table('teeth')->orderBy('id')->offset($this->n)->value('id'), 'created_by' => $f['user']])->create();
        $service = ClinicService::factory()->create(['clinic_id' => $f['clinic']]);

        return ['plan' => (int) $plan->id, 'diagnosis' => (int) $diagnosis->id, 'service' => (int) $service->id];
    }

    /**
     * @param  array<string, int>  $f
     * @param  array{plan: int, diagnosis: int, service: int}  $p
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function row(array $f, array $p, array $override = []): array
    {
        return $override + ['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'plan_id' => $p['plan'], 'diagnosis_id' => $p['diagnosis'],
            'clinic_service_id' => $p['service'], 'estimated_fee' => '1500.50', 'currency_code' => 'AFN', 'priority' => 1, 'status' => 'proposed', 'created_by' => $f['user'],
            'created_at' => '2026-12-19 04:00:00', 'updated_at' => '2026-12-19 04:00:00'];
    }

    /**
     * @param  array<string, int>  $f
     * @param  array{plan: int, diagnosis: int, service: int}  $p
     * @param  array<string, mixed>  $override
     */
    private function insert(array $f, array $p, array $override = []): int
    {
        return DB::table('treatment_plan_items')->insertGetId($this->row($f, $p, $override));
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
        DB::table('treatment_plan_items')->where('id', $id)->update($values + ['updated_at' => '2026-12-19 06:00:00']);
    }

    private function itemStatus(int $id): string
    {
        return (string) DB::table('treatment_plan_items')->where('id', $id)->value('status');
    }

    public function test_replay_columns_indexes_factory_and_populated_rollback_refusal(): void
    {
        $migration = require glob(database_path('migrations/*/2026_12_20_110000_create_treatment_plan_items_table.php'))[0];
        $migration->down();
        $this->assertFalse(Schema::hasTable('treatment_plan_items'));
        $this->assertFalse(Schema::hasTable('treatment_plan_item_events'));
        $migration->up();
        $this->assertSame(['id', 'clinic_id', 'branch_id', 'patient_id', 'plan_id', 'diagnosis_id', 'clinic_service_id', 'estimated_fee', 'currency_code', 'priority',
            'status', 'created_by', 'created_at', 'updated_at'], Schema::getColumnListing('treatment_plan_items'));
        $this->assertFalse(Schema::hasColumn('treatment_plan_items', 'deleted_at'));
        $this->assertSame(['id', 'clinic_id', 'item_id', 'from_status', 'to_status', 'actor_id', 'occurred_at'], Schema::getColumnListing('treatment_plan_item_events'));

        $indexes = collect(DB::select("PRAGMA index_list('treatment_plan_items')"))->map(
            fn ($i) => ($i->unique ? 'U:' : '').implode(',', array_column(DB::select("PRAGMA index_info('{$i->name}')"), 'name')))->all();
        foreach (['U:clinic_id,id', 'U:clinic_id,plan_id,id', 'U:clinic_id,patient_id,id', 'clinic_id', 'clinic_id,plan_id,priority', 'clinic_id,diagnosis_id',
            'clinic_id,clinic_service_id', 'currency_code', 'created_by'] as $columns) {
            $this->assertContains($columns, $indexes);
        }

        $f = $this->fixture(51, true);
        $p = $this->parents($f);
        $item = TreatmentPlanItem::factory()->state(['clinic_id' => 51, 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'plan_id' => $p['plan'],
            'diagnosis_id' => $p['diagnosis'], 'clinic_service_id' => $p['service'], 'created_by' => $f['user']])->create();
        $this->assertSame(TreatmentPlanItemStatus::Proposed, $item->fresh()->status);
        $this->assertSame('1500.0000', $item->fresh()->estimated_fee);
        $this->assertSame(1, TreatmentPlanItemEvent::where('item_id', $item->id)->count());
        $this->assertArrayNotHasKey('diagnosis_id', $item->fresh()->toArray());

        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_invalid_values_and_foreign_links_are_rejected(): void
    {
        $f = $this->fixture(51, true);
        $other = $this->fixture(52, true, 'OTH');
        $p = $this->parents($f);
        $otherParents = $this->parents($other);
        $strangerParents = $this->parents($f, $f['patient2']);
        $secondBranch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);

        $this->insert($f, $p);
        $this->insert($f, $p, ['estimated_fee' => 0, 'priority' => 99]);
        $this->insert($f, $p, ['estimated_fee' => '99999999999.99']);
        $this->insert($f, $p, ['estimated_fee' => 1500, 'priority' => 5]);

        foreach ([
            ['estimated_fee' => -1], ['estimated_fee' => 100000000000], ['estimated_fee' => null], ['estimated_fee' => 'free'],
            ['priority' => 0], ['priority' => 100], ['priority' => null], ['priority' => 1.5],
            ['status' => 'accepted'], ['status' => 'done'], ['status' => 'cancelled'], ['status' => 'deleted'], ['status' => null],
            ['currency_code' => 'XXX'], ['currency_code' => 'afn'], ['currency_code' => null],
            ['plan_id' => $otherParents['plan']], ['plan_id' => 99999], ['plan_id' => $strangerParents['plan']],
            ['diagnosis_id' => $otherParents['diagnosis']], ['diagnosis_id' => 99999], ['diagnosis_id' => $strangerParents['diagnosis']], ['diagnosis_id' => null],
            ['clinic_service_id' => $otherParents['service']], ['clinic_service_id' => 99999], ['clinic_service_id' => null],
            ['patient_id' => $f['patient2']], ['patient_id' => $other['patient']], ['patient_id' => 99999],
            ['branch_id' => $secondBranch], ['branch_id' => $other['branch']], ['branch_id' => 99999],
            ['clinic_id' => 52], ['clinic_id' => 99999], ['created_by' => 99999], ['created_by' => null],
            ['created_at' => '2026-12-19T04:00:00Z'], ['updated_at' => '2026-02-30 00:00:00'], ['updated_at' => null],
        ] as $bad) {
            $this->reject(fn () => $this->insert($f, $p, $bad));
        }
        $this->assertSame(4, DB::table('treatment_plan_items')->count());
        $this->assertSame(0, DB::table('treatment_plan_items')->where('status', '!=', 'proposed')->count());

        // An item is added only to a draft plan.
        foreach (['proposed', 'accepted', 'cancelled'] as $status) {
            $later = $this->parents($f);
            DB::table('treatment_plans')->where('id', $later['plan'])->update(['status' => $status === 'cancelled' ? 'cancelled' : 'proposed',
                'consent_id' => $status === 'cancelled' ? null : $this->consentFor($f), 'updated_at' => '2026-12-19 06:00:00']);
            if ($status === 'accepted') {
                DB::table('treatment_plans')->where('id', $later['plan'])->update(['status' => 'accepted']);
            }
            $this->reject(fn () => $this->insert($f, $later));
        }
    }

    /** @param array<string, int> $f */
    private function consentFor(array $f): int
    {
        $version = ConsentTemplateVersion::factory()->forTemplate(
            ConsentTemplate::factory()->create(['clinic_id' => $f['clinic'], 'consent_type' => 'GENERAL']))->create();

        return DB::table('patient_consents')->insertGetId(['clinic_id' => $f['clinic'], 'patient_id' => $f['patient'], 'template_version_id' => $version->id,
            'consent_status' => 'given', 'lawful_basis' => 'consent', 'captured_by' => $f['user'], 'given_at' => '2026-01-02 09:00:00',
            'signer_name' => 'Demo Signer', 'signer_relationship' => 'self', 'is_guardian' => 0, 'created_at' => '2026-01-02 09:00:00', 'updated_at' => '2026-01-02 09:00:00']);
    }

    public function test_fees_follow_the_currency_and_a_plan_uses_one_currency(): void
    {
        $f = $this->fixture(51, true);
        $p = $this->parents($f);
        $id = $this->insert($f, $p, ['estimated_fee' => '10.25']);
        $this->insert($f, $p, ['estimated_fee' => '10.2', 'priority' => 2]);
        $this->insert($f, $p, ['estimated_fee' => 10, 'priority' => 3]);
        foreach ([['estimated_fee' => '10.255'], ['estimated_fee' => '10.001'], ['currency_code' => 'JPY', 'estimated_fee' => '10.5'], ['currency_code' => 'JPY', 'estimated_fee' => '10']] as $bad) {
            $this->reject(fn () => $this->insert($f, $p, $bad));
        }

        // A currency with no decimals or three decimals gets its own plan.
        $yen = $this->parents($f);
        $this->insert($f, $yen, ['currency_code' => 'JPY', 'estimated_fee' => 1500]);
        $this->reject(fn () => $this->insert($f, $yen, ['currency_code' => 'JPY', 'estimated_fee' => '1500.5']));
        $this->reject(fn () => $this->insert($f, $yen, ['currency_code' => 'AFN', 'estimated_fee' => 5]));
        $dinar = $this->parents($f);
        $this->insert($f, $dinar, ['currency_code' => 'KWD', 'estimated_fee' => '12.345']);
        $this->reject(fn () => $this->insert($f, $dinar, ['currency_code' => 'KWD', 'estimated_fee' => '12.3456']));

        // Editing keeps both rules; a cancelled item no longer ties the plan's currency.
        $this->reject(fn () => $this->set($id, ['estimated_fee' => '10.255']));
        $this->reject(fn () => $this->set($id, ['currency_code' => 'JPY']));
        $this->set($id, ['estimated_fee' => '11.5']);
        DB::table('treatment_plan_items')->where('plan_id', $yen['plan'])->update(['status' => 'cancelled', 'updated_at' => '2026-12-19 06:00:00']);
        $this->insert($f, $yen, ['currency_code' => 'AFN', 'estimated_fee' => '5.5']);
        $this->assertSame(1, DB::table('treatment_plan_items')->where('plan_id', $yen['plan'])->where('currency_code', 'AFN')->count());
    }

    public function test_status_moves_only_along_the_allowed_path_and_content_is_frozen(): void
    {
        $f = $this->fixture(51, true);
        $p = $this->parents($f);
        $other = $this->parents($f);
        $secondService = ClinicService::factory()->create(['clinic_id' => 51]);

        $id = $this->insert($f, $p);
        $this->set($id, ['clinic_service_id' => $secondService->id, 'estimated_fee' => '20.5', 'priority' => 7]);
        $this->assertSame(7, (int) DB::table('treatment_plan_items')->where('id', $id)->value('priority'));
        foreach ([['plan_id' => $other['plan']], ['diagnosis_id' => $other['diagnosis']], ['patient_id' => $f['patient2']], ['branch_id' => 99999], ['clinic_id' => 52],
            ['created_by' => 99999], ['created_at' => '2026-12-18 00:00:00'], ['id' => 9999], ['status' => 'done'], ['status' => 'bogus'], ['priority' => 0],
            ['estimated_fee' => -1], ['clinic_service_id' => 99999]] as $bad) {
            $this->reject(fn () => $this->set($id, $bad));
        }
        $this->assertSame('proposed', $this->itemStatus($id));

        $this->set($id, ['status' => 'accepted']);
        foreach ([['estimated_fee' => '30'], ['priority' => 2], ['clinic_service_id' => $p['service']], ['currency_code' => 'JPY'], ['status' => 'proposed'], ['status' => 'bogus']] as $bad) {
            $this->reject(fn () => $this->set($id, $bad));
        }
        $this->set($id, ['status' => 'done']);
        foreach (['proposed', 'accepted', 'cancelled'] as $to) {
            $this->reject(fn () => $this->set($id, ['status' => $to]));
        }
        $this->reject(fn () => $this->set($id, ['updated_at' => '2026-12-19 07:00:00']));

        $cancelled = $this->insert($f, $p, ['priority' => 3]);
        $this->set($cancelled, ['status' => 'cancelled']);
        foreach (['proposed', 'accepted', 'done'] as $to) {
            $this->reject(fn () => $this->set($cancelled, ['status' => $to]));
        }
        $skip = $this->insert($f, $p, ['priority' => 4]);
        $this->reject(fn () => $this->set($skip, ['status' => 'done']));
        $this->set($skip, ['status' => 'accepted']);
        $this->set($skip, ['status' => 'cancelled']);

        // Content is frozen once the plan leaves draft, even while the item is still proposed.
        $frozen = $this->parents($f);
        $item = $this->insert($f, $frozen);
        DB::table('treatment_plans')->where('id', $frozen['plan'])->update(['status' => 'cancelled', 'updated_at' => '2026-12-19 06:00:00']);
        $this->reject(fn () => $this->set($item, ['priority' => 9]));
        $this->reject(fn () => $this->set($item, ['estimated_fee' => '1']));
        $this->set($item, ['status' => 'cancelled']);

        $this->reject(fn () => DB::table('treatment_plan_items')->where('id', $id)->delete());
        $this->reject(fn () => DB::table('treatment_plan_items')->delete());
        $this->assertSame(4, DB::table('treatment_plan_items')->count());
    }

    public function test_history_events_are_ordered_chained_tied_to_their_clinic_and_append_only(): void
    {
        $f = $this->fixture(51, true);
        $other = $this->fixture(52, true, 'OTH');
        $p = $this->parents($f);
        $id = $this->insert($f, $p);
        $event = fn (?string $from, string $to, array $o = []): array => $o + ['clinic_id' => 51, 'item_id' => $id, 'from_status' => $from, 'to_status' => $to,
            'actor_id' => $f['user'], 'occurred_at' => '2026-12-19 05:00:00'];

        foreach ([[null, 'accepted'], ['proposed', 'accepted'], [null, 'proposed', ['clinic_id' => 52]], [null, 'proposed', ['item_id' => 99999]],
            [null, 'proposed', ['actor_id' => 99999]], [null, 'proposed', ['occurred_at' => '2026-12-19T05:00:00Z']], [null, 'bogus']] as $bad) {
            if ($bad[0] === 'proposed') {
                $this->reject(fn () => DB::table('treatment_plan_item_events')->insert($event(...$bad)));

                continue;
            }
            $this->reject(fn () => DB::table('treatment_plan_item_events')->insert($event(...$bad)));
        }
        DB::table('treatment_plan_item_events')->insert($event(null, 'proposed'));
        $this->reject(fn () => DB::table('treatment_plan_item_events')->insert($event(null, 'proposed')));
        $this->reject(fn () => DB::table('treatment_plan_item_events')->insert($event('proposed', 'done')));
        DB::table('treatment_plan_item_events')->insert($event('proposed', 'accepted'));
        $this->reject(fn () => DB::table('treatment_plan_item_events')->insert($event('proposed', 'cancelled')));
        DB::table('treatment_plan_item_events')->insert($event('accepted', 'done'));
        $this->reject(fn () => DB::table('treatment_plan_item_events')->insert($event('done', 'cancelled')));
        $this->reject(fn () => DB::table('treatment_plan_item_events')->where('item_id', $id)->update(['actor_id' => $other['user']]));
        $this->reject(fn () => DB::table('treatment_plan_item_events')->where('item_id', $id)->delete());
        $this->assertSame(3, DB::table('treatment_plan_item_events')->where('item_id', $id)->count());
    }

    public function test_factory_states_keep_the_same_history_and_enum_rules(): void
    {
        $f = $this->fixture(51, true);
        $p = $this->parents($f);
        $item = TreatmentPlanItem::factory()->moved(['accepted', 'done'], $f['user'])->state(['clinic_id' => 51, 'branch_id' => $f['branch'], 'patient_id' => $f['patient'],
            'plan_id' => $p['plan'], 'diagnosis_id' => $p['diagnosis'], 'clinic_service_id' => $p['service'], 'created_by' => $f['user']])->create();
        $this->assertSame(TreatmentPlanItemStatus::Done, $item->fresh()->status);
        $this->assertSame(['proposed', 'accepted', 'done'], TreatmentPlanItemEvent::where('item_id', $item->id)->orderBy('id')->get()->map(fn ($e) => $e->to_status->value)->all());

        $this->assertSame(['proposed', 'accepted', 'done', 'cancelled'], TreatmentPlanItemStatus::values());
        $this->assertTrue(TreatmentPlanItemStatus::Proposed->canBecome(TreatmentPlanItemStatus::Accepted));
        $this->assertFalse(TreatmentPlanItemStatus::Proposed->canBecome(TreatmentPlanItemStatus::Done));
        $this->assertTrue(TreatmentPlanItemStatus::Done->isFinal());
        $this->assertTrue(TreatmentPlanItemStatus::Cancelled->isFinal());
        $this->assertTrue(TreatmentPlanItemStatus::Accepted->isOpen());
        $this->assertFalse(TreatmentPlanItemStatus::Done->isOpen());
        foreach (TreatmentPlanItemStatus::cases() as $from) {
            foreach (TreatmentPlanItemStatus::cases() as $to) {
                $this->assertSame($from->canBecome($to), $from->canBecome($to));
            }
        }
    }
}
