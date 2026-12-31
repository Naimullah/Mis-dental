<?php

namespace Tests\Feature;

use App\Models\ClinicServices\ClinicService;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\Diagnoses\Diagnosis;
use App\Models\TreatmentPlans\TreatmentPlan;
use App\Models\TreatmentPlans\TreatmentPlanItem;
use App\Models\TreatmentPlans\TreatmentPlanItemTooth;
use Database\Seeders\DiagnosisCodes\DiagnosisCodeSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class TreatmentPlanItemToothSchemaTest extends TestCase
{
    use BuildsExaminationFixtures;
    use RefreshDatabase;

    private const MIGRATION = 'migrations/treatment/2026_12_31_220000_create_treatment_plan_item_teeth_table.php';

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
        DB::table('currencies')->insertOrIgnore(['code' => 'AFN', 'english_name' => 'Afghani', 'symbol' => null, 'minor_units' => 2, 'is_active' => 1]);
    }

    /**
     * A proposed item of a new draft plan.
     *
     * @param  array<string, int>  $f
     * @return array{plan: int, item: int}
     */
    private function item(array $f): array
    {
        $plan = TreatmentPlan::factory()->state(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'primary_dentist_id' => $f['dentist'],
            'plan_no' => 'TP-'.str_pad((string) ++$this->n, 6, '0', STR_PAD_LEFT), 'created_by' => $f['user']])->create();
        $diagnosis = Diagnosis::factory()->state(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'dentist_id' => $f['dentist'],
            'diagnosis_code' => DB::table('diagnosis_codes')->orderBy('code')->value('code'), 'tooth_id' => DB::table('teeth')->orderBy('id')->offset($this->n)->value('id'), 'created_by' => $f['user']])->create();
        $item = DB::table('treatment_plan_items')->insertGetId(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'plan_id' => $plan->id,
            'diagnosis_id' => $diagnosis->id, 'clinic_service_id' => ClinicService::factory()->create(['clinic_id' => $f['clinic']])->id, 'estimated_fee' => '10',
            'currency_code' => 'AFN', 'priority' => 1, 'status' => 'proposed', 'created_by' => $f['user'], 'created_at' => '2026-12-19 04:00:00', 'updated_at' => '2026-12-19 04:00:00']);

        return ['plan' => (int) $plan->id, 'item' => $item];
    }

    /**
     * @param  array<string, int>  $f
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function row(array $f, int $item, int $tooth, array $override = []): array
    {
        return $override + ['plan_item_id' => $item, 'tooth_id' => $tooth, 'clinic_id' => $f['clinic'], 'created_by' => $f['user'], 'created_at' => '2026-12-19 04:00:00'];
    }

    /** @param array<string, int> $f */
    private function consent(array $f): int
    {
        $version = ConsentTemplateVersion::factory()->forTemplate(ConsentTemplate::factory()->create(['clinic_id' => $f['clinic'], 'consent_type' => 'GENERAL']))->create();

        return DB::table('patient_consents')->insertGetId(['clinic_id' => $f['clinic'], 'patient_id' => $f['patient'], 'template_version_id' => $version->id,
            'consent_status' => 'given', 'lawful_basis' => 'consent', 'captured_by' => $f['user'], 'given_at' => '2026-01-02 09:00:00',
            'signer_name' => 'Demo Signer', 'signer_relationship' => 'self', 'is_guardian' => 0, 'created_at' => '2026-01-02 09:00:00', 'updated_at' => '2026-01-02 09:00:00']);
    }

    private function tooth(string $code): int
    {
        return (int) DB::table('teeth')->where('tooth_code', $code)->value('id');
    }

    private function reject(callable $write): void
    {
        try {
            $write();
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('The database accepted a write it must refuse.');
    }

    public function test_links_are_unique_per_item_with_model_factory_indexes_and_guarded_rollback(): void
    {
        $f = $this->fixture(51, true);
        $p = $this->item($f);
        $this->assertSame(['plan_item_id', 'tooth_id', 'clinic_id', 'created_by', 'created_at'], Schema::getColumnListing('treatment_plan_item_teeth'));
        $indexes = array_column(Schema::getIndexes('treatment_plan_item_teeth'), 'columns', 'name');
        $this->assertSame(['tooth_id'], $indexes['treatment_plan_item_teeth_tooth']);
        $this->assertSame(['clinic_id', 'plan_item_id'], $indexes['treatment_plan_item_teeth_clinic_item']);

        TreatmentPlanItemTooth::factory()->state(['clinic_id' => $f['clinic'], 'plan_item_id' => $p['item'], 'tooth_id' => $this->tooth('11'), 'created_by' => $f['user']])->create();
        DB::table('treatment_plan_item_teeth')->insert($this->row($f, $p['item'], $this->tooth('51')));
        $links = TreatmentPlanItem::findOrFail($p['item'])->teeth()->with(['tooth', 'item', 'creator'])->orderBy('tooth_id')->get();
        $this->assertSame(['11', '51'], $links->map(fn ($l) => $l->tooth->tooth_code)->all());
        $this->assertSame($p['item'], (int) $links[0]->item->id);

        $this->reject(fn () => DB::table('treatment_plan_item_teeth')->insert($this->row($f, $p['item'], $this->tooth('11'))));
        $this->reject(fn () => DB::statement("INSERT OR REPLACE INTO treatment_plan_item_teeth VALUES ({$p['item']}, {$this->tooth('11')}, {$f['clinic']}, {$f['user']}, '2026-12-20 00:00:00')"));
        try {
            $links[0]->delete();
            $this->fail('The model must refuse deletes.');
        } catch (LogicException) {
            $this->assertSame(2, DB::table('treatment_plan_item_teeth')->count());
        }

        $migration = require database_path(self::MIGRATION);
        try {
            $migration->down();
            $this->fail('Retained links must block the rollback.');
        } catch (RuntimeException) {
            $this->assertTrue(Schema::hasTable('treatment_plan_item_teeth'));
        }
        DB::table('treatment_plan_item_teeth')->delete();
        $migration->down();
        $this->assertFalse(Schema::hasTable('treatment_plan_item_teeth'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('treatment_plan_item_teeth'));
    }

    public function test_invalid_values_and_foreign_links_are_rejected(): void
    {
        $f = $this->fixture(51, true);
        $other = $this->fixture(52, true);
        $p = $this->item($f);
        $q = $this->item($other);
        $tooth = $this->tooth('11');
        foreach ([['tooth_id' => 9999], ['tooth_id' => null], ['plan_item_id' => 9999], ['plan_item_id' => $q['item']], ['clinic_id' => $other['clinic']],
            ['created_by' => 9999], ['created_by' => null], ['created_at' => null], ['created_at' => 'yesterday'], ['created_at' => '2026-02-30 00:00:00']] as $bad) {
            $this->reject(fn () => DB::table('treatment_plan_item_teeth')->insert($this->row($f, $p['item'], $tooth, $bad)));
        }
        $this->assertSame(0, DB::table('treatment_plan_item_teeth')->count());
    }

    public function test_links_are_draft_data_only_while_the_item_is_proposed_in_a_draft_plan(): void
    {
        $f = $this->fixture(51, true);
        $p = $this->item($f);
        DB::table('treatment_plan_item_teeth')->insert($this->row($f, $p['item'], $this->tooth('11')));
        $this->reject(fn () => DB::table('treatment_plan_item_teeth')->update(['tooth_id' => $this->tooth('12')]));
        $this->assertSame(1, DB::table('treatment_plan_item_teeth')->delete());
        DB::table('treatment_plan_item_teeth')->insert($this->row($f, $p['item'], $this->tooth('11')));

        $frozen = function (int $item) use ($f): void {
            $this->reject(fn () => DB::table('treatment_plan_item_teeth')->where('plan_item_id', $item)->delete());
            $this->reject(fn () => DB::table('treatment_plan_item_teeth')->insert($this->row($f, $item, $this->tooth('12'))));
            $this->assertSame(1, DB::table('treatment_plan_item_teeth')->where('plan_item_id', $item)->count());
        };

        // A cancelled item of a draft plan.
        $cancelled = $this->item($f);
        DB::table('treatment_plan_item_teeth')->insert($this->row($f, $cancelled['item'], $this->tooth('11')));
        DB::table('treatment_plan_items')->where('id', $cancelled['item'])->update(['status' => 'cancelled', 'updated_at' => '2026-12-19 05:00:00']);
        $frozen($cancelled['item']);

        // A proposed item whose plan left draft.
        DB::table('treatment_plans')->where('id', $p['plan'])->update(['status' => 'proposed', 'consent_id' => $this->consent($f), 'updated_at' => '2026-12-19 05:00:00']);
        $frozen($p['item']);

        // Neither the item nor the tooth can be removed from under a link.
        $this->reject(fn () => DB::table('treatment_plan_items')->where('id', $p['item'])->delete());
        $this->reject(fn () => DB::table('teeth')->where('id', $this->tooth('11'))->delete());
    }
}
