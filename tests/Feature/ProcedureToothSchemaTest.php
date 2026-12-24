<?php

namespace Tests\Feature;

use App\Models\ClinicServices\ClinicService;
use App\Models\TreatmentPlans\ProcedureTooth;
use App\Models\TreatmentPlans\SessionProcedure;
use App\Models\TreatmentPlans\TreatmentPlan;
use App\Models\TreatmentPlans\TreatmentSession;
use Database\Seeders\DiagnosisCodes\DiagnosisCodeSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class ProcedureToothSchemaTest extends TestCase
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
        DB::table('currencies')->insertOrIgnore(['code' => 'AFN', 'english_name' => 'Afghani', 'symbol' => null, 'minor_units' => 2, 'is_active' => 1]);
    }

    /**
     * A planned procedure in an in-progress session of the clinic.
     *
     * @param  array<string, int>  $f
     * @return array{procedure: int, session: int}
     */
    private function procedure(array $f, bool $started = true): array
    {
        $plan = TreatmentPlan::factory()->state(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'primary_dentist_id' => $f['dentist'],
            'plan_no' => 'TP-'.str_pad((string) ++$this->n, 6, '0', STR_PAD_LEFT), 'created_by' => $f['user']])->create();
        $session = TreatmentSession::factory()->state(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'dentist_id' => $f['dentist'],
            'plan_id' => $plan->id, 'created_by' => $f['user']])->moved($started ? ['in_progress'] : [], $f['user'])->create();
        $service = ClinicService::factory()->create(['clinic_id' => $f['clinic']]);
        $procedure = SessionProcedure::factory()->state(['clinic_id' => $f['clinic'], 'session_id' => $session->id, 'clinic_service_id' => $service->id, 'created_by' => $f['user']])->create();

        return ['procedure' => (int) $procedure->id, 'session' => (int) $session->id];
    }

    private function tooth(int $offset = 0): int
    {
        return (int) DB::table('teeth')->orderBy('id')->offset($offset)->value('id');
    }

    /**
     * @param  array<string, int>  $f
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function row(array $f, int $procedure, int $tooth, array $override = []): array
    {
        return $override + ['procedure_id' => $procedure, 'tooth_id' => $tooth, 'clinic_id' => $f['clinic'], 'created_by' => $f['user'], 'created_at' => '2026-12-19 04:10:00'];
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

    public function test_a_planned_procedure_takes_teeth_once_each_and_the_model_and_factory_work(): void
    {
        $f = $this->fixture(41, true);
        $p = $this->procedure($f);

        DB::table('procedure_teeth')->insert($this->row($f, $p['procedure'], $this->tooth(0)));
        $link = ProcedureTooth::factory()->state(['clinic_id' => $f['clinic'], 'procedure_id' => $p['procedure'], 'tooth_id' => $this->tooth(1), 'created_by' => $f['user']])->create();

        $this->assertSame(2, DB::table('procedure_teeth')->count());
        $this->assertSame($this->tooth(1), (int) $link->tooth_id);
        $procedure = SessionProcedure::findOrFail($p['procedure']);
        $this->assertSame([$this->tooth(0), $this->tooth(1)], $procedure->teeth->pluck('tooth_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame($p['procedure'], (int) $procedure->teeth->first()->procedure->id);
        $this->assertSame((int) DB::table('teeth')->where('id', $this->tooth(0))->value('id'), (int) $procedure->teeth->first()->tooth->id);
        $this->assertSame($f['user'], (int) $procedure->teeth->first()->creator->id);
        $pk = collect(DB::select("PRAGMA table_info('procedure_teeth')"))->where('pk', '>', 0)->sortBy('pk')->pluck('name')->values()->all();
        $this->assertSame(['procedure_id', 'tooth_id'], $pk);

        $this->reject(fn () => DB::table('procedure_teeth')->insert($this->row($f, $p['procedure'], $this->tooth(0))));
        $this->assertSame(['procedure_teeth_clinic_procedure', 'procedure_teeth_created_by', 'procedure_teeth_tooth'],
            collect(DB::select("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'procedure_teeth' AND name NOT LIKE 'sqlite_%' ORDER BY name"))->pluck('name')->all());
    }

    public function test_invalid_values_and_foreign_links_are_rejected(): void
    {
        $f = $this->fixture(41, true);
        $other = $this->fixture(42, true, 'OTH');
        $p = $this->procedure($f);
        $tooth = $this->tooth();

        foreach ([
            ['tooth_id' => 99999], ['procedure_id' => 99999], ['clinic_id' => $other['clinic']], ['clinic_id' => 99999], ['created_by' => 99999],
            ['created_at' => '2026-12-19T04:10:00'], ['created_at' => 'yesterday'], ['created_at' => null], ['tooth_id' => null], ['procedure_id' => null], ['created_by' => null],
        ] as $bad) {
            $this->reject(fn () => DB::table('procedure_teeth')->insert($this->row($f, $p['procedure'], $tooth, $bad)));
        }
        $this->assertSame(0, DB::table('procedure_teeth')->count());
        $this->assertTrue(Schema::hasColumns('procedure_teeth', ['procedure_id', 'tooth_id', 'clinic_id', 'created_by', 'created_at']));
        $this->assertFalse(Schema::hasColumns('procedure_teeth', ['id', 'deleted_at', 'status']));
    }

    public function test_links_are_draft_data_only_while_the_procedure_is_planned_in_an_open_session(): void
    {
        $f = $this->fixture(41, true);
        $p = $this->procedure($f);
        DB::table('procedure_teeth')->insert($this->row($f, $p['procedure'], $this->tooth(0)));
        DB::table('procedure_teeth')->insert($this->row($f, $p['procedure'], $this->tooth(1)));

        // A link is never edited, even while planned; remove it and add another.
        $this->reject(fn () => DB::table('procedure_teeth')->where('tooth_id', $this->tooth(0))->update(['tooth_id' => $this->tooth(2)]));
        $this->reject(fn () => DB::table('procedure_teeth')->where('tooth_id', $this->tooth(0))->update(['created_by' => $f['user']]));
        DB::table('procedure_teeth')->where('tooth_id', $this->tooth(1))->delete();
        $this->assertSame(1, DB::table('procedure_teeth')->count());
        DB::table('procedure_teeth')->insert($this->row($f, $p['procedure'], $this->tooth(2)));

        // Once performed the links are frozen and never deleted, and none can be added.
        DB::table('session_procedures')->where('id', $p['procedure'])->update(['status' => 'performed', 'performed_at' => '2026-12-19 05:10:00', 'updated_at' => '2026-12-19 05:10:00']);
        $this->reject(fn () => DB::table('procedure_teeth')->insert($this->row($f, $p['procedure'], $this->tooth(3))));
        $this->reject(fn () => DB::table('procedure_teeth')->where('tooth_id', $this->tooth(2))->delete());
        $this->reject(fn () => DB::table('procedure_teeth')->delete());

        // Voided keeps them too.
        DB::table('session_procedures')->where('id', $p['procedure'])->update(['status' => 'entered_in_error', 'updated_at' => '2026-12-19 05:30:00']);
        $this->reject(fn () => DB::table('procedure_teeth')->delete());
        $this->reject(fn () => DB::table('procedure_teeth')->insert($this->row($f, $p['procedure'], $this->tooth(3))));
        $this->assertSame(2, DB::table('procedure_teeth')->count());
    }

    public function test_a_planned_session_takes_teeth_and_a_voided_procedure_takes_none(): void
    {
        $f = $this->fixture(41, true);
        $planned = $this->procedure($f, false);
        DB::table('procedure_teeth')->insert($this->row($f, $planned['procedure'], $this->tooth(0)));
        $this->assertSame(1, DB::table('procedure_teeth')->count(), 'a planned session still takes teeth');

        $closed = $this->procedure($f);
        DB::table('session_procedures')->where('id', $closed['procedure'])->update(['status' => 'entered_in_error', 'updated_at' => '2026-12-19 05:30:00']);
        $this->reject(fn () => DB::table('procedure_teeth')->insert($this->row($f, $closed['procedure'], $this->tooth(0))));
    }

    public function test_parents_cannot_be_deleted_or_retargeted_and_teeth_stay(): void
    {
        $f = $this->fixture(41, true);
        $p = $this->procedure($f);
        DB::table('procedure_teeth')->insert($this->row($f, $p['procedure'], $this->tooth(0)));

        $this->reject(fn () => DB::table('session_procedures')->where('id', $p['procedure'])->delete());
        $this->reject(fn () => DB::table('teeth')->where('id', $this->tooth(0))->delete());
        $this->reject(fn () => DB::table('session_procedures')->where('id', $p['procedure'])->update(['id' => 99999]));
        $this->assertSame(1, DB::table('procedure_teeth')->count());
    }

    public function test_the_model_refuses_updates_and_deletes_and_the_migration_refuses_to_drop_retained_rows(): void
    {
        $f = $this->fixture(41, true);
        $p = $this->procedure($f);
        $link = ProcedureTooth::factory()->state(['clinic_id' => $f['clinic'], 'procedure_id' => $p['procedure'], 'tooth_id' => $this->tooth(0), 'created_by' => $f['user']])->create();

        foreach ([fn () => $link->delete(), fn () => $link->forceFill(['created_at' => '2026-12-20 00:00:00'])->save()] as $write) {
            try {
                $write();
                $this->fail('Expected the model to refuse.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        $migration = require glob(database_path('migrations/*/2026_12_20_140000_create_procedure_teeth_table.php'))[0];
        try {
            $migration->down();
            $this->fail('Expected down() to refuse with rows.');
        } catch (RuntimeException) {
            $this->assertSame(1, DB::table('procedure_teeth')->count());
        }
        DB::table('procedure_teeth')->delete();
        $migration->down();
        $this->assertFalse(Schema::hasTable('procedure_teeth'));
    }
}
