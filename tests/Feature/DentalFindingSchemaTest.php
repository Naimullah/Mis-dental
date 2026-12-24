<?php

namespace Tests\Feature;

use App\Enums\DentalFindingSeverity;
use App\Enums\DentalFindingStatus;
use App\Models\Audit\AuditLog;
use App\Models\DentalFindings\DentalFinding;
use App\Models\Examinations\Examination;
use App\Models\Users\User;
use Database\Seeders\Appointments\DemoAppointmentSeeder;
use Database\Seeders\ClinicRooms\DemoClinicRoomSeeder;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\DentalFindings\DemoDentalFindingSeeder;
use Database\Seeders\DentistSchedules\DemoDentistScheduleSeeder;
use Database\Seeders\Examinations\DemoExaminationSeeder;
use Database\Seeders\FindingCodes\FindingCodeSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class DentalFindingSchemaTest extends TestCase
{
    use BuildsExaminationFixtures;
    use RefreshDatabase;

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
        $this->seed(FindingCodeSeeder::class);
    }

    /** @param array<string, int> $f */
    private function examination(array $f, ?int $patient = null): int
    {
        return Examination::factory()->forBranch($f['clinic'], $f['branch'])
            ->state(['patient_id' => $patient ?? $f['patient'], 'dentist_id' => $f['dentist'], 'created_by' => $f['user']])->create()->id;
    }

    /**
     * @param  array<string, int>  $f
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function row(array $f, int $examination, array $override = []): array
    {
        return $override + ['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'examination_id' => $examination, 'patient_id' => $f['patient'],
            'tooth_id' => $this->tooth('16'), 'finding_code' => 'CARIES', 'severity' => 'mild', 'notes' => 'Synthetic note', 'recorded_at' => '2026-12-19 04:00:00',
            'status' => 'recorded', 'created_by' => $f['user'], 'updated_at' => '2026-12-19 04:00:00', 'withdrawn_at' => null, 'withdrawn_by' => null];
    }

    private function tooth(string $code): int
    {
        return (int) DB::table('teeth')->where('tooth_code', $code)->value('id');
    }

    /**
     * @param  array<string, int>  $f
     * @param  array<string, mixed>  $override
     */
    private function insert(array $f, int $examination, array $override = []): int
    {
        return DB::table('dental_findings')->insertGetId($this->row($f, $examination, $override));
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

    public function test_replay_columns_indexes_factory_and_populated_rollback_refusal(): void
    {
        $migration = require glob(database_path('migrations/*/2026_12_17_180000_create_dental_findings_table.php'))[0];
        $migration->down();
        $this->assertFalse(Schema::hasTable('dental_findings'));
        $migration->up();
        $this->assertSame(['id', 'clinic_id', 'branch_id', 'examination_id', 'patient_id', 'tooth_id', 'finding_code', 'severity', 'notes', 'recorded_at',
            'status', 'created_by', 'updated_at', 'withdrawn_at', 'withdrawn_by'], Schema::getColumnListing('dental_findings'));
        $this->assertFalse(Schema::hasColumn('dental_findings', 'deleted_at'));

        $unique = collect(DB::select("PRAGMA index_list('dental_findings')"))->filter(fn ($i) => $i->unique)->map(
            fn ($i) => implode(',', array_column(DB::select("PRAGMA index_info('{$i->name}')"), 'name')))->all();
        foreach (['clinic_id,id', 'clinic_id,examination_id,id', 'clinic_id,patient_id,id'] as $columns) {
            $this->assertContains($columns, $unique);
        }
        $indexed = collect(DB::select("PRAGMA index_list('dental_findings')"))->map(
            fn ($i) => implode(',', array_column(DB::select("PRAGMA index_info('{$i->name}')"), 'name')))->all();
        foreach (['clinic_id', 'clinic_id,examination_id', 'clinic_id,patient_id', 'tooth_id'] as $columns) {
            $this->assertContains($columns, $indexed);
        }

        $f = $this->fixture(51, true);
        $finding = DentalFinding::factory()->state(['clinic_id' => 51, 'branch_id' => $f['branch'], 'examination_id' => $this->examination($f), 'patient_id' => $f['patient'],
            'finding_code' => 'CARIES', 'created_by' => $f['user'], 'tooth_id' => $this->tooth('16')])->create();
        $this->assertSame(DentalFindingStatus::Recorded, $finding->fresh()->status);
        $this->assertSame(DentalFindingSeverity::Mild, $finding->fresh()->severity);
        $json = $finding->fresh()->toArray();
        $this->assertArrayNotHasKey('notes', $json);

        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_invalid_values_and_foreign_links_are_rejected(): void
    {
        $f = $this->fixture(51, true);
        $other = $this->fixture(52, true, 'OTH');
        $exam = $this->examination($f);
        $otherExam = $this->examination($other);
        $secondBranch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);

        $this->insert($f, $exam);
        $this->insert($f, $exam, ['tooth_id' => null, 'notes' => null]);
        foreach ([
            'severity' => ['', 'critical', 'MILD', null],
            'notes' => ['', '   ', "\t\n", "bad\0note", str_repeat('x', 2001)],
            'recorded_at' => ['2026-12-19', 'tomorrow', '2026-12-19T04:00:00', null],
            'status' => ['withdrawn', 'done', '', null],
            'updated_at' => ['yesterday', null],
            'finding_code' => ['NO_SUCH_CODE', null, 'caries'],
            'tooth_id' => [999999],
            'withdrawn_by' => [$f['user']],
            'withdrawn_at' => ['2026-12-19 05:00:00'],
        ] as $field => $values) {
            foreach ($values as $value) {
                $this->reject(fn () => $this->insert($f, $exam, [$field => $value, 'tooth_id' => $field === 'tooth_id' ? $value : $this->tooth('21')]));
            }
        }
        $this->reject(fn () => $this->insert($f, $otherExam, ['tooth_id' => $this->tooth('22')]));
        $this->reject(fn () => $this->insert($other, $exam, ['tooth_id' => $this->tooth('22')]));
        $this->reject(fn () => $this->insert($f, $exam, ['patient_id' => $f['patient2'], 'tooth_id' => $this->tooth('22')]));
        $this->reject(fn () => $this->insert($f, $exam, ['patient_id' => $other['patient'], 'tooth_id' => $this->tooth('22')]));
        $this->reject(fn () => $this->insert($f, $exam, ['branch_id' => $secondBranch, 'tooth_id' => $this->tooth('22')]));
        $this->reject(fn () => $this->insert($f, $exam, ['branch_id' => $other['branch'], 'tooth_id' => $this->tooth('22')]));
        $this->reject(fn () => $this->insert($f, $exam, ['clinic_id' => 999, 'tooth_id' => $this->tooth('22')]));
        $this->reject(fn () => $this->insert($f, $exam, ['created_by' => 999999, 'tooth_id' => $this->tooth('22')]));
        $this->reject(fn () => $this->insert($f, 999999, ['tooth_id' => $this->tooth('22')]));
        $this->assertSame(2, DB::table('dental_findings')->count());

        $this->insert($f, $exam, ['notes' => str_repeat('y', 2000), 'tooth_id' => $this->tooth('22'), 'severity' => 'severe']);
        $this->insert($f, $exam, ['notes' => "دندان درد\nدوم", 'tooth_id' => $this->tooth('55'), 'finding_code' => 'MISSING_TOOTH', 'severity' => 'moderate']);
        $this->assertSame(4, DB::table('dental_findings')->count());
    }

    public function test_one_recorded_finding_per_tooth_and_code_and_a_withdrawn_one_does_not_block(): void
    {
        $f = $this->fixture(51, true);
        $exam = $this->examination($f);
        $second = $this->examination($f, $f['patient2']);

        $first = $this->insert($f, $exam);
        $this->reject(fn () => $this->insert($f, $exam, ['severity' => 'severe']));
        $this->insert($f, $exam, ['finding_code' => 'RESTORATION']);
        $this->insert($f, $exam, ['tooth_id' => $this->tooth('17')]);
        $this->insert($f, $second, ['patient_id' => $f['patient2']]);

        $this->insert($f, $exam, ['tooth_id' => null]);
        $this->reject(fn () => $this->insert($f, $exam, ['tooth_id' => null, 'severity' => 'severe']));

        DB::table('dental_findings')->where('id', $first)->update(['status' => 'withdrawn', 'withdrawn_at' => '2026-12-19 05:00:00', 'withdrawn_by' => $f['user']]);
        $this->insert($f, $exam, ['severity' => 'severe']);
        $this->assertSame(1, DB::table('dental_findings')->where(['examination_id' => $exam, 'status' => 'withdrawn'])->count());
    }

    public function test_status_moves_only_to_withdrawn_a_withdrawn_row_is_frozen_and_identity_is_fixed(): void
    {
        $f = $this->fixture(51, true);
        $other = $this->fixture(52, true, 'OTH');
        $exam = $this->examination($f);
        $id = $this->insert($f, $exam);
        $row = fn () => DB::table('dental_findings')->where('id', $id);

        $row()->update(['severity' => 'severe', 'notes' => 'Edited note', 'updated_at' => '2026-12-19 04:30:00']);
        $row()->update(['notes' => null]);
        foreach ([['id' => 999], ['clinic_id' => 52], ['branch_id' => $other['branch']], ['examination_id' => $exam + 1], ['patient_id' => $f['patient2']],
            ['tooth_id' => $this->tooth('21')], ['tooth_id' => null], ['finding_code' => 'RESTORATION'], ['recorded_at' => '2026-01-01 00:00:00'],
            ['created_by' => $other['user']]] as $change) {
            $this->reject(fn () => $row()->update($change));
        }
        $this->reject(fn () => $row()->update(['status' => 'withdrawn']));
        $this->reject(fn () => $row()->update(['status' => 'withdrawn', 'withdrawn_at' => '2026-12-19 05:00:00']));
        $this->reject(fn () => $row()->update(['status' => 'done']));
        $this->reject(fn () => $row()->update(['withdrawn_at' => '2026-12-19 05:00:00', 'withdrawn_by' => $f['user']]));
        $this->reject(fn () => $row()->delete());

        $row()->update(['status' => 'withdrawn', 'withdrawn_at' => '2026-12-19 05:00:00', 'withdrawn_by' => $f['user'], 'updated_at' => '2026-12-19 05:00:00']);
        foreach ([['severity' => 'mild'], ['notes' => 'Rewritten'], ['updated_at' => '2026-12-19 06:00:00'], ['withdrawn_at' => '2026-12-19 06:00:00'],
            ['withdrawn_by' => $other['user']], ['status' => 'recorded', 'withdrawn_at' => null, 'withdrawn_by' => null]] as $change) {
            $this->reject(fn () => $row()->update($change));
        }
        $this->reject(fn () => $row()->delete());
        $this->reject(fn () => DB::table('dental_findings')->insert($this->row($f, $exam, ['id' => $id])));
        $this->assertSame('withdrawn', $row()->value('status'));
        $this->assertTrue(DentalFindingStatus::Recorded->canBecome(DentalFindingStatus::Withdrawn));
        $this->assertFalse(DentalFindingStatus::Withdrawn->canBecome(DentalFindingStatus::Recorded));
    }

    public function test_factory_withdrawn_state_and_unsafe_text_stays_hidden(): void
    {
        $f = $this->fixture(51, true);
        $exam = $this->examination($f);
        $finding = DentalFinding::factory()->withdrawn($f['user'])->state(['clinic_id' => 51, 'branch_id' => $f['branch'], 'examination_id' => $exam,
            'patient_id' => $f['patient'], 'finding_code' => 'CARIES', 'created_by' => $f['user'], 'tooth_id' => $this->tooth('16')])->create();
        $this->assertSame(DentalFindingStatus::Withdrawn, $finding->fresh()->status);
        $this->assertSame($f['user'], $finding->fresh()->withdrawn_by);
        $this->assertSame(['mild', 'moderate', 'severe'], DentalFindingSeverity::values());
        $this->assertSame(['recorded', 'withdrawn'], DentalFindingStatus::values());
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

    private function callSeeder(string $class = DemoDentalFindingSeeder::class): void
    {
        app()->call($class.'@run');
    }

    public function test_demo_seeder_is_idempotent_audited_without_notes_and_skips_missing_data(): void
    {
        $this->callSeeder();
        $this->assertSame(0, DB::table('dental_findings')->count());

        $this->demoClinics();
        $this->fixture(43, true, 'OTH');
        $this->callSeeder();
        $this->assertSame(0, DB::table('dental_findings')->count(), 'no demo examinations yet');

        $this->callSeeder(DemoAppointmentSeeder::class);
        $this->callSeeder(DemoExaminationSeeder::class);
        $this->callSeeder();
        $this->callSeeder();

        $this->assertSame(8, DB::table('dental_findings')->count());
        $this->assertSame(0, DB::table('dental_findings')->where('clinic_id', 43)->count());
        $this->assertSame(['recorded' => 3, 'withdrawn' => 1], DB::table('dental_findings')->where('clinic_id', 41)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all());
        $this->assertSame(0, DB::table('dental_findings')->whereNull('tooth_id')->count());
        $this->assertSame(2, DB::table('dental_findings')->where('clinic_id', 41)->where('patient_id', DB::table('patients')->where(['clinic_id' => 41, 'patient_no' => 'PT-000001'])->value('id'))->count());
        $this->assertSame(8, AuditLog::where('action', 'dental_finding.created')->count());
        $this->assertSame(2, AuditLog::where('action', 'dental_finding.withdrawn')->count());
        $this->assertSame(['console'], AuditLog::where('action', 'like', 'dental_finding.%')->pluck('source')->unique()->values()->all());
        $everything = json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()]);
        $this->assertStringNotContainsString('Demo finding note', $everything);
    }

    public function test_demo_seeder_rolls_back_when_audit_storage_fails_and_is_in_the_demo_list(): void
    {
        $this->demoClinics();
        $this->callSeeder(DemoAppointmentSeeder::class);
        $this->callSeeder(DemoExaminationSeeder::class);
        DB::unprepared("CREATE TRIGGER fail_finding_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'dental_finding.withdrawn' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->callSeeder();
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertSame(0, DB::table('dental_findings')->count());
        }
        DB::unprepared('DROP TRIGGER fail_finding_audit');

        $source = file_get_contents((new \ReflectionClass(DemoDataSeeder::class))->getFileName());
        $this->assertStringContainsString('DemoDentalFindingSeeder::class,', $source);
    }
}
