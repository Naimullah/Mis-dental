<?php

namespace Tests\Feature;

use App\Enums\TreatmentPlanStatus;
use App\Models\Audit\AuditLog;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\TreatmentPlans\TreatmentPlan;
use App\Models\TreatmentPlans\TreatmentPlanEvent;
use App\Models\Users\User;
use Database\Seeders\ClinicRooms\DemoClinicRoomSeeder;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\DentistSchedules\DemoDentistScheduleSeeder;
use Database\Seeders\TreatmentPlans\DemoTreatmentPlanSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class TreatmentPlanSchemaTest extends TestCase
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
     * A consent of a patient in a state, on a template of the given type.
     *
     * @param  array<string, int>  $f
     */
    private function consent(array $f, string $type = 'GENERAL', string $status = 'given', ?int $patient = null): int
    {
        $version = ConsentTemplateVersion::factory()->forTemplate(ConsentTemplate::factory()->create(['clinic_id' => $f['clinic'], 'consent_type' => $type]))->create();

        return DB::table('patient_consents')->insertGetId(['clinic_id' => $f['clinic'], 'patient_id' => $patient ?? $f['patient'], 'template_version_id' => $version->id,
            'consent_status' => $status, 'lawful_basis' => 'consent', 'captured_by' => $f['user'], 'given_at' => $status === 'draft' ? null : '2026-01-02 09:00:00',
            'signer_name' => 'Demo Signer', 'signer_relationship' => 'self', 'is_guardian' => 0, 'created_at' => '2026-01-02 09:00:00', 'updated_at' => '2026-01-02 09:00:00']);
    }

    /**
     * @param  array<string, int>  $f
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function row(array $f, array $override = []): array
    {
        return $override + ['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'primary_dentist_id' => $f['dentist'],
            'plan_no' => 'TP-'.str_pad((string) ++$this->n, 6, '0', STR_PAD_LEFT), 'plan_date' => '2026-12-19', 'status' => 'draft', 'notes' => 'Synthetic plan note',
            'consent_id' => null, 'supersedes_plan_id' => null, 'created_by' => $f['user'], 'created_at' => '2026-12-19 04:00:00', 'updated_at' => '2026-12-19 04:00:00'];
    }

    /**
     * @param  array<string, int>  $f
     * @param  array<string, mixed>  $override
     */
    private function insert(array $f, array $override = []): int
    {
        return DB::table('treatment_plans')->insertGetId($this->row($f, $override));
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

    /**
     * @param  array<string, int>  $f
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function event(array $f, int $id, ?string $from, string $to, array $override = []): array
    {
        return $override + ['clinic_id' => $f['clinic'], 'plan_id' => $id, 'from_status' => $from, 'to_status' => $to, 'actor_id' => $f['user'], 'occurred_at' => '2026-12-19 05:00:00'];
    }

    private function planStatus(int $id): string
    {
        return (string) DB::table('treatment_plans')->where('id', $id)->value('status');
    }

    /** @param array<string, mixed> $values */
    private function set(int $id, array $values): void
    {
        DB::table('treatment_plans')->where('id', $id)->update($values + ['updated_at' => '2026-12-19 06:00:00']);
    }

    public function test_replay_columns_indexes_consent_key_factory_and_populated_rollback_refusal(): void
    {
        $migration = require glob(database_path('migrations/*/2026_12_20_100000_create_treatment_plans_table.php'))[0];
        $migration->down();
        $this->assertFalse(Schema::hasTable('treatment_plans'));
        $this->assertFalse(Schema::hasTable('treatment_plan_events'));
        $this->assertFalse(Schema::hasIndex('patient_consents', ['clinic_id', 'patient_id', 'id'], 'unique'));
        $migration->up();
        $this->assertTrue(Schema::hasIndex('patient_consents', ['clinic_id', 'patient_id', 'id'], 'unique'));
        $this->assertSame(['id', 'clinic_id', 'branch_id', 'patient_id', 'primary_dentist_id', 'plan_no', 'plan_date', 'status', 'notes', 'consent_id',
            'supersedes_plan_id', 'created_by', 'created_at', 'updated_at'], Schema::getColumnListing('treatment_plans'));
        $this->assertFalse(Schema::hasColumn('treatment_plans', 'deleted_at'));
        $this->assertSame(['id', 'clinic_id', 'plan_id', 'from_status', 'to_status', 'actor_id', 'occurred_at'], Schema::getColumnListing('treatment_plan_events'));

        $indexes = collect(DB::select("PRAGMA index_list('treatment_plans')"))->map(
            fn ($i) => ($i->unique ? 'U:' : '').implode(',', array_column(DB::select("PRAGMA index_info('{$i->name}')"), 'name')))->all();
        foreach (['U:clinic_id,plan_no', 'U:clinic_id,id', 'U:clinic_id,patient_id,id', 'U:clinic_id,branch_id,id', 'U:supersedes_plan_id', 'clinic_id', 'clinic_id,patient_id',
            'clinic_id,primary_dentist_id', 'clinic_id,consent_id', 'clinic_id,branch_id,plan_date'] as $columns) {
            $this->assertContains($columns, $indexes);
        }

        $f = $this->fixture(51, true);
        $plan = TreatmentPlan::factory()->state(['clinic_id' => 51, 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'primary_dentist_id' => $f['dentist'],
            'plan_no' => 'TP-000001', 'created_by' => $f['user']])->create();
        $this->assertSame(TreatmentPlanStatus::Draft, $plan->fresh()->status);
        $this->assertSame(1, TreatmentPlanEvent::where('plan_id', $plan->id)->count());
        $this->assertArrayNotHasKey('notes', $plan->fresh()->toArray());

        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_invalid_values_and_foreign_links_are_rejected(): void
    {
        $f = $this->fixture(51, true);
        $other = $this->fixture(52, true, 'OTH');
        $consent = $this->consent($f);
        $otherPatientConsent = $this->consent($f, 'GENERAL', 'given', $f['patient2']);
        $otherClinicConsent = $this->consent($other);
        $secondBranch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);

        $this->insert($f, ['plan_no' => 'TP-ABC-1', 'plan_date' => '2026-02-28', 'notes' => str_repeat('x', 2000)]);
        $this->insert($f, ['notes' => null]);
        $this->insert($f, ['notes' => "Dari line one\nسطر دوم"]);
        $this->insert($f, ['status' => 'draft', 'consent_id' => $consent]);
        $this->insert($other, ['plan_no' => 'TP-ABC-1']);
        $this->insert($f, ['branch_id' => $secondBranch]);

        foreach ([
            ['plan_no' => 'TP-ABC-1'],
            ['plan_no' => ''], ['plan_no' => 'tp-000009'], ['plan_no' => 'TP 9'], ['plan_no' => 'TP_9'], ['plan_no' => str_repeat('A', 41)],
            ['plan_date' => '2026-02-30'], ['plan_date' => '2026-12-19 04:00:00'], ['plan_date' => 'tomorrow'], ['plan_date' => null],
            ['notes' => ''], ['notes' => '   '], ['notes' => str_repeat('x', 2001)], ['notes' => "a\0b"],
            ['status' => 'proposed'], ['status' => 'accepted'], ['status' => 'proposed', 'consent_id' => $consent], ['status' => 'superseded', 'consent_id' => $consent],
            ['status' => 'deleted'], ['status' => null],
            ['consent_id' => $otherPatientConsent], ['consent_id' => $otherClinicConsent], ['consent_id' => 99999],
            ['primary_dentist_id' => $other['dentist']], ['primary_dentist_id' => 99999],
            ['patient_id' => $other['patient']], ['patient_id' => 99999], ['branch_id' => $other['branch']], ['branch_id' => 99999],
            ['clinic_id' => 99999], ['created_by' => 99999], ['created_by' => null],
            ['created_at' => '2026-12-19T04:00:00Z'], ['updated_at' => '2026-02-30 00:00:00'], ['updated_at' => null],
            ['supersedes_plan_id' => 99999],
        ] as $bad) {
            $this->reject(fn () => $this->insert($f, $bad));
        }
        $this->assertSame(0, DB::table('treatment_plans')->where('status', '!=', 'draft')->count());
        $this->assertSame(1, DB::table('treatment_plans')->where('clinic_id', 52)->count());
    }

    public function test_status_moves_only_along_the_allowed_path_and_content_is_frozen(): void
    {
        $f = $this->fixture(51, true);
        $consent = $this->consent($f);
        $paths = ['draft' => [], 'proposed' => ['proposed'], 'accepted' => ['proposed', 'accepted'], 'in_progress' => ['proposed', 'accepted', 'in_progress'],
            'completed' => ['proposed', 'accepted', 'in_progress', 'completed'], 'rejected' => ['proposed', 'rejected'], 'cancelled' => ['cancelled']];
        $allowed = ['draft' => ['proposed', 'cancelled'], 'proposed' => ['accepted', 'rejected', 'cancelled'], 'accepted' => ['in_progress', 'cancelled'],
            'in_progress' => ['completed', 'cancelled'], 'completed' => [], 'rejected' => [], 'cancelled' => []];

        foreach ($paths as $from => $path) {
            foreach (TreatmentPlanStatus::values() as $to) {
                if ($to === $from) {
                    continue;
                }
                $id = $this->insert($f);
                foreach ($path as $step) {
                    $this->set($id, ['status' => $step, 'consent_id' => $consent]);
                }
                $this->assertSame($from, $this->planStatus($id));
                $consentFor = in_array($to, ['draft', 'cancelled'], true) && $from === 'draft' ? null : $consent;
                if (in_array($to, $allowed[$from], true)) {
                    $this->set($id, ['status' => $to] + ($from === 'draft' ? ['consent_id' => $consentFor] : []));
                    $this->assertSame($to, $this->planStatus($id), "$from to $to");
                } else {
                    // Includes superseded from every state: it needs an accepted new version (tested below).
                    $this->reject(fn () => $this->set($id, ['status' => $to] + ($from === 'draft' ? ['consent_id' => $consent] : [])));
                    $this->assertSame($from, $this->planStatus($id), "$from to $to refused");
                }
            }
        }

        // Draft edits are free; after leaving draft the dentist, date, notes and consent are frozen.
        $second = $this->consent($f, 'SURGICAL');
        $id = $this->insert($f);
        $this->set($id, ['notes' => 'Edited', 'plan_date' => '2026-12-18', 'consent_id' => $consent, 'primary_dentist_id' => $f['dentist']]);
        $this->set($id, ['status' => 'proposed', 'consent_id' => $second, 'notes' => null]);
        foreach ([['notes' => 'Changed'], ['plan_date' => '2026-12-17'], ['consent_id' => $consent], ['primary_dentist_id' => 99999]] as $bad) {
            $this->reject(fn () => $this->set($id, $bad));
        }
        // Identity never changes, even in a draft.
        $draft = $this->insert($f);
        $other = $this->fixture(52, true, 'OTH');
        foreach ([['id' => 99999], ['clinic_id' => 52], ['branch_id' => $other['branch']], ['patient_id' => $f['patient2']], ['plan_no' => 'TP-999999'],
            ['created_by' => $other['user']], ['created_at' => '2026-12-18 04:00:00'], ['supersedes_plan_id' => $id]] as $bad) {
            $this->reject(fn () => $this->set($draft, $bad));
        }
        $this->set($id, ['status' => 'rejected']);
        $this->reject(fn () => $this->set($id, ['updated_at' => '2026-12-19 07:00:00']));
        $this->reject(fn () => DB::table('treatment_plans')->where('id', $id)->delete());
        $this->reject(fn () => DB::table('treatment_plans')->where('id', $draft)->delete());
    }

    public function test_new_version_replaces_an_accepted_plan_only_once_it_is_accepted(): void
    {
        $f = $this->fixture(51, true);
        $consent = $this->consent($f);
        $old = $this->insert($f);
        // A draft or proposed plan cannot have a new version.
        $this->reject(fn () => $this->insert($f, ['supersedes_plan_id' => $old]));
        $this->set($old, ['status' => 'proposed', 'consent_id' => $consent]);
        $this->reject(fn () => $this->insert($f, ['supersedes_plan_id' => $old]));
        $this->set($old, ['status' => 'accepted']);

        // Another patient's plan cannot be replaced.
        $this->reject(fn () => $this->insert($f, ['patient_id' => $f['patient2'], 'supersedes_plan_id' => $old]));
        $new = $this->insert($f, ['supersedes_plan_id' => $old]);
        $this->assertSame('draft', $this->planStatus($new));
        // One version only per plan, and a plan cannot replace itself.
        $this->reject(fn () => $this->insert($f, ['supersedes_plan_id' => $old]));
        $this->reject(fn () => $this->set($new, ['supersedes_plan_id' => $new]));

        // The old plan is superseded only once the new version is accepted.
        $this->reject(fn () => $this->set($old, ['status' => 'superseded']));
        $this->set($new, ['status' => 'proposed', 'consent_id' => $consent]);
        $this->reject(fn () => $this->set($old, ['status' => 'superseded']));
        $this->set($new, ['status' => 'accepted']);
        $this->set($old, ['status' => 'superseded']);
        $this->assertSame('superseded', $this->planStatus($old));
        $this->reject(fn () => $this->set($old, ['status' => 'in_progress']));
        $this->reject(fn () => $this->set($old, ['notes' => 'Edited']));

        // A running plan can be replaced too; the new version may then run.
        $this->set($new, ['status' => 'in_progress']);
        $third = $this->insert($f, ['supersedes_plan_id' => $new]);
        $this->set($third, ['status' => 'proposed', 'consent_id' => $consent]);
        $this->set($third, ['status' => 'accepted']);
        $this->set($new, ['status' => 'superseded']);
        $this->assertSame(['superseded', 'superseded', 'accepted'], [$this->planStatus($old), $this->planStatus($new), $this->planStatus($third)]);
    }

    public function test_history_events_are_ordered_chained_tied_to_their_clinic_and_append_only(): void
    {
        $f = $this->fixture(51, true);
        $this->fixture(52, true, 'OTH');
        $id = $this->insert($f);
        $this->reject(fn () => DB::table('treatment_plan_events')->insert($this->event($f, $id, 'draft', 'proposed')));
        DB::table('treatment_plan_events')->insert($this->event($f, $id, null, 'draft'));
        $this->reject(fn () => DB::table('treatment_plan_events')->insert($this->event($f, $id, null, 'draft')));
        $this->reject(fn () => DB::table('treatment_plan_events')->insert($this->event($f, $id, 'draft', 'accepted')));
        $this->reject(fn () => DB::table('treatment_plan_events')->insert($this->event($f, $id, 'draft', 'draft')));
        $this->reject(fn () => DB::table('treatment_plan_events')->insert($this->event($f, $id, 'draft', 'proposed', ['clinic_id' => 52])));
        $this->reject(fn () => DB::table('treatment_plan_events')->insert($this->event($f, $id, 'draft', 'proposed', ['actor_id' => 99999])));
        $this->reject(fn () => DB::table('treatment_plan_events')->insert($this->event($f, $id, 'draft', 'proposed', ['occurred_at' => '2026-02-30 00:00:00'])));
        $this->reject(fn () => DB::table('treatment_plan_events')->insert($this->event($f, $id, null, 'proposed')));
        $this->reject(fn () => DB::table('treatment_plan_events')->insert($this->event($f, 99999, null, 'draft')));
        foreach ([['draft', 'proposed'], ['proposed', 'accepted'], ['accepted', 'superseded']] as [$from, $to]) {
            DB::table('treatment_plan_events')->insert($this->event($f, $id, $from, $to));
        }
        $this->reject(fn () => DB::table('treatment_plan_events')->insert($this->event($f, $id, 'superseded', 'in_progress')));
        $this->assertSame([null, 'draft', 'proposed', 'accepted'], TreatmentPlanEvent::where('plan_id', $id)->orderBy('id')->get()->map(fn ($e) => $e->from_status?->value)->all());
        $this->reject(fn () => DB::table('treatment_plan_events')->where('plan_id', $id)->update(['to_status' => 'rejected']));
        $this->reject(fn () => DB::table('treatment_plan_events')->where('plan_id', $id)->delete());
    }

    public function test_factory_states_keep_the_same_history_and_enum_rules(): void
    {
        $f = $this->fixture(51, true);
        $consent = $this->consent($f);
        $base = ['clinic_id' => 51, 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'primary_dentist_id' => $f['dentist'], 'created_by' => $f['user']];
        $done = TreatmentPlan::factory()->state($base + ['plan_no' => 'TP-000001', 'consent_id' => $consent])->moved(['proposed', 'accepted', 'in_progress', 'completed'], $f['user'])->create();
        $rejected = TreatmentPlan::factory()->state($base + ['plan_no' => 'TP-000002', 'consent_id' => $consent])->moved(['proposed', 'rejected'], $f['user'])->create();

        $this->assertSame([TreatmentPlanStatus::Completed, TreatmentPlanStatus::Rejected], [$done->fresh()->status, $rejected->fresh()->status]);
        $this->assertSame(['draft', 'proposed', 'accepted', 'in_progress', 'completed'], $done->events->map(fn ($e) => $e->to_status->value)->all());
        $this->assertNull($done->events->first()->from_status);
        $this->assertCount(3, $rejected->events);
        $this->assertSame(['draft', 'proposed', 'accepted', 'in_progress', 'completed', 'rejected', 'cancelled', 'superseded'], TreatmentPlanStatus::values());
        foreach (['completed', 'rejected', 'cancelled', 'superseded'] as $final) {
            $this->assertTrue(TreatmentPlanStatus::from($final)->isFinal(), $final);
        }
        $this->assertTrue(TreatmentPlanStatus::Accepted->canBeRevised());
        $this->assertFalse(TreatmentPlanStatus::Proposed->canBeRevised());
        $this->assertFalse(TreatmentPlanStatus::Draft->canBecome(TreatmentPlanStatus::Accepted));
    }

    private function demoClinics(): void
    {
        foreach ([['DEMO-KABUL', 41], ['DEMO-HERAT', 42]] as [$code, $id]) {
            $f = $this->fixture($id, true);
            DB::table('clinics')->where('id', $id)->update(['code' => $code]);
            DB::table('clinic_branches')->where('id', $f['branch'])->update(['time_zone' => 'Asia/Kabul']);
        }
        $admin = User::factory()->create();
        $role = DB::table('roles')->where('code', 'platform_admin')->value('id')
            ?? DB::table('roles')->insertGetId(['code' => 'platform_admin', 'name' => 'Platform admin', 'scope' => 'platform', 'is_system' => true]);
        DB::table('user_roles')->insert(['user_id' => $admin->id, 'role_id' => $role, 'assigned_at' => now()]);
        app()->call([app(DemoClinicRoomSeeder::class), 'run']);
        app()->call([app(DemoDentistScheduleSeeder::class), 'run']);
    }

    private function callSeeder(): void
    {
        app()->call(DemoTreatmentPlanSeeder::class.'@run');
    }

    public function test_demo_seeder_is_idempotent_audited_without_notes_and_skips_what_lacks_a_consent(): void
    {
        $this->callSeeder();
        $this->assertSame(0, DB::table('treatment_plans')->count());

        $this->demoClinics();
        $this->fixture(43, true, 'OTH');
        $user = (int) DB::table('users')->value('id');
        $this->callSeeder();
        // Without any given consent only the drafts are made (plans 3 and 4), in each demo clinic.
        $this->assertSame(['TP-DEMO-3', 'TP-DEMO-3', 'TP-DEMO-4', 'TP-DEMO-4'], DB::table('treatment_plans')->orderBy('plan_no')->pluck('plan_no')->all());

        foreach ([41, 42] as $clinic) {
            foreach (['PT-000001', 'PT-000002'] as $no) {
                $patient = (int) DB::table('patients')->where(['clinic_id' => $clinic, 'patient_no' => $no])->value('id');
                $this->consent(['clinic' => $clinic, 'user' => $user], 'RADIOGRAPHY', 'given', $patient);
                $this->consent(['clinic' => $clinic, 'user' => $user], 'ORTHODONTIC', 'given', $patient);
            }
        }
        $this->callSeeder();
        $this->callSeeder();

        $this->assertSame(10, DB::table('treatment_plans')->count());
        $this->assertSame(0, DB::table('treatment_plans')->where('clinic_id', 43)->count());
        $this->assertEquals(['cancelled' => 1, 'draft' => 1, 'in_progress' => 1, 'rejected' => 1, 'superseded' => 1],
            DB::table('treatment_plans')->where('clinic_id', 41)->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status')->all());
        $this->assertSame(2, DB::table('treatment_plans')->whereNotNull('supersedes_plan_id')->count());
        $this->assertSame(0, DB::table('treatment_plans')->whereNotNull('consent_id')->whereIn('status', ['draft', 'cancelled'])->count());
        $this->assertSame(0, DB::table('treatment_plans as p')->join('patient_consents as c', 'c.id', '=', 'p.consent_id')
            ->where('c.consent_status', '!=', 'given')->count());
        $this->assertSame(0, DB::table('treatment_plans as p')->join('patient_consents as c', 'c.id', '=', 'p.consent_id')
            ->join('consent_template_versions as v', 'v.id', '=', 'c.template_version_id')->join('consent_templates as t', 't.id', '=', 'v.template_id')
            ->where('t.consent_type', 'RADIOGRAPHY')->count(), 'only treatment-type consents');
        $this->assertSame(10, AuditLog::where('action', 'treatment_plan.created')->count());
        $this->assertSame(['console'], AuditLog::where('action', 'like', 'treatment_plan.%')->pluck('source')->unique()->values()->all());
        $everything = json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()]);
        $this->assertStringNotContainsString('Demo plan', $everything);
    }

    public function test_demo_seeder_rolls_back_when_audit_storage_fails_and_is_in_the_demo_list(): void
    {
        $this->demoClinics();
        DB::unprepared("CREATE TRIGGER fail_plan_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'treatment_plan.created' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->callSeeder();
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertSame(0, DB::table('treatment_plans')->count());
            $this->assertSame(0, DB::table('treatment_plan_events')->count());
        }
        DB::unprepared('DROP TRIGGER fail_plan_audit');

        $source = file_get_contents((new \ReflectionClass(DemoDataSeeder::class))->getFileName());
        $this->assertStringContainsString('DemoTreatmentPlanSeeder::class,', $source);
    }
}
