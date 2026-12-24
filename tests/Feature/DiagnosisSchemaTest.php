<?php

namespace Tests\Feature;

use App\Enums\DiagnosisStatus;
use App\Models\Audit\AuditLog;
use App\Models\Diagnoses\Diagnosis;
use App\Models\Diagnoses\DiagnosisEvent;
use App\Models\Examinations\Examination;
use App\Models\Users\User;
use Database\Seeders\Appointments\DemoAppointmentSeeder;
use Database\Seeders\ClinicRooms\DemoClinicRoomSeeder;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\DentistSchedules\DemoDentistScheduleSeeder;
use Database\Seeders\Diagnoses\DemoDiagnosisSeeder;
use Database\Seeders\DiagnosisCodes\DiagnosisCodeSeeder;
use Database\Seeders\Examinations\DemoExaminationSeeder;
use Database\Seeders\LocaleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class DiagnosisSchemaTest extends TestCase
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
        $this->seed(DiagnosisCodeSeeder::class);
        $this->seed(LocaleSeeder::class);
    }

    private function tooth(string $code): int
    {
        return (int) DB::table('teeth')->where('tooth_code', $code)->value('id');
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
    private function row(array $f, array $override = []): array
    {
        return $override + ['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'examination_id' => null,
            'dentist_id' => $f['dentist'], 'tooth_id' => $this->tooth('16'), 'diagnosis_code' => 'DENTAL_CARIES', 'diagnosis_text' => 'Synthetic diagnosis',
            'status' => 'provisional', 'authored_locale_code' => null, 'created_by' => $f['user'], 'created_at' => '2026-12-19 04:00:00', 'updated_at' => '2026-12-19 04:00:00'];
    }

    /**
     * @param  array<string, int>  $f
     * @param  array<string, mixed>  $override
     */
    private function insert(array $f, array $override = []): int
    {
        return DB::table('diagnoses')->insertGetId($this->row($f, $override));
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

    /** @param array<string, int> $f */
    private function event(array $f, int $id, ?string $from, string $to, array $override = []): array
    {
        return $override + ['clinic_id' => $f['clinic'], 'diagnosis_id' => $id, 'from_status' => $from, 'to_status' => $to, 'actor_id' => $f['user'], 'occurred_at' => '2026-12-19 05:00:00'];
    }

    public function test_replay_columns_indexes_factory_and_populated_rollback_refusal(): void
    {
        $migration = require glob(database_path('migrations/*/2026_12_17_190000_create_diagnoses_table.php'))[0];
        $migration->down();
        $this->assertFalse(Schema::hasTable('diagnoses'));
        $this->assertFalse(Schema::hasTable('diagnosis_events'));
        $migration->up();
        $this->assertSame(['id', 'clinic_id', 'branch_id', 'patient_id', 'examination_id', 'dentist_id', 'tooth_id', 'diagnosis_code', 'diagnosis_text',
            'status', 'authored_locale_code', 'created_by', 'created_at', 'updated_at'], Schema::getColumnListing('diagnoses'));
        $this->assertFalse(Schema::hasColumn('diagnoses', 'deleted_at'));
        $this->assertSame(['id', 'clinic_id', 'diagnosis_id', 'from_status', 'to_status', 'actor_id', 'occurred_at'], Schema::getColumnListing('diagnosis_events'));

        $indexes = collect(DB::select("PRAGMA index_list('diagnoses')"))->map(
            fn ($i) => ($i->unique ? 'U:' : '').implode(',', array_column(DB::select("PRAGMA index_info('{$i->name}')"), 'name')))->all();
        foreach (['U:clinic_id,id', 'U:clinic_id,patient_id,id', 'U:clinic_id,branch_id,id', 'clinic_id', 'clinic_id,patient_id', 'clinic_id,examination_id', 'clinic_id,dentist_id', 'tooth_id'] as $columns) {
            $this->assertContains($columns, $indexes);
        }

        $f = $this->fixture(51, true);
        $diagnosis = Diagnosis::factory()->state(['clinic_id' => 51, 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'dentist_id' => $f['dentist'],
            'diagnosis_code' => 'DENTAL_CARIES', 'created_by' => $f['user'], 'tooth_id' => $this->tooth('16')])->create();
        $this->assertSame(DiagnosisStatus::Provisional, $diagnosis->fresh()->status);
        $this->assertSame(1, DiagnosisEvent::where('diagnosis_id', $diagnosis->id)->count());
        $json = $diagnosis->fresh()->toArray();
        $this->assertArrayNotHasKey('diagnosis_code', $json);
        $this->assertArrayNotHasKey('diagnosis_text', $json);

        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_invalid_values_and_foreign_links_are_rejected(): void
    {
        $f = $this->fixture(51, true);
        $other = $this->fixture(52, true, 'OTH');
        $exam = $this->examination($f);
        $otherExam = $this->examination($other);
        $secondPatientExam = $this->examination($f, $f['patient2']);
        $secondBranch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);

        $this->insert($f);
        $this->insert($f, ['examination_id' => $exam, 'tooth_id' => null]);
        foreach ([
            'diagnosis_text' => ['', '   ', "\t\n", "bad\0text", str_repeat('x', 2001), null],
            'diagnosis_code' => ['NO_SUCH_CODE', 'dental_caries', null],
            'status' => ['confirmed', 'resolved', 'entered_in_error', 'done', '', null],
            'created_at' => ['yesterday', '2026-12-19', null],
            'updated_at' => ['yesterday', null],
            'authored_locale_code' => ['zz-ZZ'],
            'tooth_id' => [999999],
        ] as $field => $values) {
            foreach ($values as $value) {
                $this->reject(fn () => $this->insert($f, [$field => $value, 'tooth_id' => $field === 'tooth_id' ? $value : $this->tooth('21')]));
            }
        }
        $this->reject(fn () => $this->insert($f, ['examination_id' => $otherExam, 'tooth_id' => $this->tooth('22')]));
        $this->reject(fn () => $this->insert($f, ['examination_id' => $secondPatientExam, 'tooth_id' => $this->tooth('22')]));
        $this->reject(fn () => $this->insert($f, ['examination_id' => 999999, 'tooth_id' => $this->tooth('22')]));
        $this->reject(fn () => $this->insert($f, ['patient_id' => $other['patient'], 'tooth_id' => $this->tooth('22')]));
        $this->reject(fn () => $this->insert($f, ['dentist_id' => $other['dentist'], 'tooth_id' => $this->tooth('22')]));
        $this->reject(fn () => $this->insert($f, ['branch_id' => $other['branch'], 'tooth_id' => $this->tooth('22')]));
        $this->reject(fn () => $this->insert($f, ['branch_id' => $secondBranch, 'examination_id' => $exam, 'tooth_id' => $this->tooth('22')]));
        $this->reject(fn () => $this->insert($f, ['clinic_id' => 999, 'tooth_id' => $this->tooth('22')]));
        $this->reject(fn () => $this->insert($f, ['created_by' => 999999, 'tooth_id' => $this->tooth('22')]));
        $this->assertSame(2, DB::table('diagnoses')->count());

        $this->insert($f, ['diagnosis_text' => str_repeat('y', 2000), 'tooth_id' => $this->tooth('22'), 'authored_locale_code' => 'fa-AF', 'diagnosis_code' => 'PULPITIS']);
        $this->insert($f, ['diagnosis_text' => "دندان درد\nدوم", 'tooth_id' => $this->tooth('55'), 'diagnosis_code' => 'GINGIVITIS']);
        $this->assertSame(4, DB::table('diagnoses')->count());
    }

    public function test_one_open_diagnosis_per_patient_tooth_and_code(): void
    {
        $f = $this->fixture(51, true);
        $first = $this->insert($f);
        $this->reject(fn () => $this->insert($f));
        $this->insert($f, ['diagnosis_code' => 'PULPITIS']);
        $this->insert($f, ['tooth_id' => $this->tooth('17')]);
        $this->insert($f, ['patient_id' => $f['patient2']]);
        $this->insert($f, ['tooth_id' => null]);
        $this->reject(fn () => $this->insert($f, ['tooth_id' => null]));

        DB::table('diagnoses')->where('id', $first)->update(['status' => 'confirmed']);
        $this->reject(fn () => $this->insert($f));
        DB::table('diagnoses')->where('id', $first)->update(['status' => 'resolved']);
        $second = $this->insert($f);
        $this->reject(fn () => $this->insert($f));
        DB::table('diagnoses')->where('id', $second)->update(['status' => 'entered_in_error']);
        $this->insert($f);
        $this->assertEquals(['resolved' => 1, 'entered_in_error' => 1, 'provisional' => 5], DB::table('diagnoses')->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status')->all());
    }

    public function test_status_moves_only_along_the_allowed_path_and_content_never_changes(): void
    {
        $f = $this->fixture(51, true);
        $other = $this->fixture(52, true, 'OTH');
        $exam = $this->examination($f);
        $row = fn (int $id) => DB::table('diagnoses')->where('id', $id);
        $id = $this->insert($f);

        foreach ([['id' => 999], ['clinic_id' => 52], ['branch_id' => $other['branch']], ['patient_id' => $f['patient2']], ['examination_id' => $exam],
            ['dentist_id' => $other['dentist']], ['tooth_id' => $this->tooth('21')], ['tooth_id' => null], ['diagnosis_code' => 'PULPITIS'],
            ['diagnosis_text' => 'Rewritten'], ['authored_locale_code' => 'fa-AF'], ['created_by' => $other['user']], ['created_at' => '2026-01-01 00:00:00']] as $change) {
            $this->reject(fn () => $row($id)->update($change));
        }
        $this->reject(fn () => $row($id)->update(['status' => 'done']));
        $row($id)->update(['updated_at' => '2026-12-19 04:30:00']);

        $moves = [
            'provisional' => ['confirmed', 'resolved', 'entered_in_error'],
            'confirmed' => ['resolved', 'entered_in_error'],
            'resolved' => ['entered_in_error'],
            'entered_in_error' => [],
        ];
        $spare = DB::table('teeth')->orderBy('id')->pluck('id')->slice(20)->values();
        $n = 0;
        foreach ($moves as $from => $allowed) {
            foreach (array_keys($moves) as $to) {
                $probe = $this->insert($f, ['tooth_id' => $spare[$n++]]);
                // Walk the probe to $from along a legal path, then try the move.
                if ($from !== 'provisional') {
                    $row($probe)->update(['status' => $from]);
                }
                if ($to === $from && $from !== 'entered_in_error') {
                    continue; // Staying in a state is not a move; the service refuses it, the database sees no change.
                }
                if (in_array($to, $allowed, true)) {
                    $row($probe)->update(['status' => $to]);
                    $this->assertSame($to, $row($probe)->value('status'), "$from to $to");
                } else {
                    $this->reject(fn () => $row($probe)->update(['status' => $to]));
                    $this->assertSame($from, $row($probe)->value('status'), "$from to $to refused");
                }
            }
        }
        $final = $this->insert($f, ['tooth_id' => $this->tooth('55')]);
        $row($final)->update(['status' => 'entered_in_error']);
        foreach ([['updated_at' => '2026-12-19 06:00:00'], ['status' => 'provisional'], ['status' => 'confirmed']] as $change) {
            $this->reject(fn () => $row($final)->update($change));
        }
        $this->reject(fn () => $row($final)->delete());
        $this->reject(fn () => $row($id)->delete());
        $this->reject(fn () => DB::table('diagnoses')->insert($this->row($f, ['id' => $id, 'tooth_id' => $this->tooth('31')])));
        $this->assertTrue(DiagnosisStatus::Provisional->canBecome(DiagnosisStatus::Confirmed));
        $this->assertTrue(DiagnosisStatus::Resolved->canBecome(DiagnosisStatus::EnteredInError));
        $this->assertFalse(DiagnosisStatus::Resolved->canBecome(DiagnosisStatus::Confirmed));
        $this->assertFalse(DiagnosisStatus::EnteredInError->canBecome(DiagnosisStatus::Provisional));
        $this->assertTrue(DiagnosisStatus::Confirmed->isOpen());
        $this->assertFalse(DiagnosisStatus::Resolved->isOpen());
    }

    public function test_events_follow_each_other_are_tied_to_their_clinic_and_never_changed(): void
    {
        $f = $this->fixture(51, true);
        $other = $this->fixture(52, true, 'OTH');
        $id = $this->insert($f);
        $events = fn () => DB::table('diagnosis_events');

        $this->reject(fn () => $events()->insert($this->event($f, $id, null, 'confirmed')));
        $this->reject(fn () => $events()->insert($this->event($f, $id, 'provisional', 'confirmed')));
        $this->reject(fn () => $events()->insert($this->event($f, $id, null, 'provisional', ['clinic_id' => 52])));
        $this->reject(fn () => $events()->insert($this->event($f, 999999, null, 'provisional')));
        $this->reject(fn () => $events()->insert($this->event($f, $id, null, 'provisional', ['actor_id' => 999999])));
        $this->reject(fn () => $events()->insert($this->event($f, $id, null, 'provisional', ['occurred_at' => 'later'])));
        $events()->insert($this->event($f, $id, null, 'provisional'));
        $this->reject(fn () => $events()->insert($this->event($f, $id, null, 'provisional')));
        $this->reject(fn () => $events()->insert($this->event($f, $id, 'confirmed', 'resolved')));
        $this->reject(fn () => $events()->insert($this->event($f, $id, 'provisional', 'provisional')));
        $events()->insert($this->event($f, $id, 'provisional', 'confirmed'));
        $this->reject(fn () => $events()->insert($this->event($f, $id, 'confirmed', 'provisional')));
        $events()->insert($this->event($f, $id, 'confirmed', 'resolved'));
        $events()->insert($this->event($f, $id, 'resolved', 'entered_in_error'));
        $this->reject(fn () => $events()->insert($this->event($f, $id, 'entered_in_error', 'confirmed')));

        $this->reject(fn () => $events()->where('to_status', 'confirmed')->update(['actor_id' => $other['user']]));
        $this->reject(fn () => $events()->where('to_status', 'resolved')->delete());
        $this->assertSame(['provisional', 'confirmed', 'resolved', 'entered_in_error'], $events()->orderBy('id')->pluck('to_status')->all());
        $this->assertSame(4, DiagnosisEvent::where('diagnosis_id', $id)->count());
    }

    public function test_factory_moved_state_keeps_the_same_history_the_service_keeps(): void
    {
        $f = $this->fixture(51, true);
        $base = ['clinic_id' => 51, 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'dentist_id' => $f['dentist'], 'created_by' => $f['user']];
        $resolved = Diagnosis::factory()->state($base + ['diagnosis_code' => 'DENTAL_CARIES', 'tooth_id' => $this->tooth('16')])->moved(['confirmed', 'resolved'], $f['user'])->create();
        $voided = Diagnosis::factory()->state($base + ['diagnosis_code' => 'PULPITIS', 'tooth_id' => $this->tooth('16')])->moved(['entered_in_error'], $f['user'])->create();

        $this->assertSame([DiagnosisStatus::Resolved, DiagnosisStatus::EnteredInError], [$resolved->fresh()->status, $voided->fresh()->status]);
        $this->assertSame(['provisional', 'confirmed', 'resolved'], $resolved->events->map(fn ($e) => $e->to_status->value)->all());
        $this->assertNull($resolved->events->first()->from_status);
        $this->assertCount(2, $voided->events);
        $this->assertSame(['provisional', 'confirmed', 'resolved', 'entered_in_error'], DiagnosisStatus::values());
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

    private function callSeeder(string $class = DemoDiagnosisSeeder::class): void
    {
        app()->call($class.'@run');
    }

    public function test_demo_seeder_is_idempotent_audited_without_code_or_text_and_skips_missing_data(): void
    {
        $this->callSeeder();
        $this->assertSame(0, DB::table('diagnoses')->count());

        $this->demoClinics();
        $this->fixture(43, true, 'OTH');
        $this->callSeeder(DemoAppointmentSeeder::class);
        $this->callSeeder(DemoExaminationSeeder::class);
        $this->callSeeder();
        $this->callSeeder();

        $this->assertSame(8, DB::table('diagnoses')->count());
        $this->assertSame(0, DB::table('diagnoses')->where('clinic_id', 43)->count());
        $this->assertEquals(['confirmed' => 1, 'entered_in_error' => 1, 'provisional' => 1, 'resolved' => 1],
            DB::table('diagnoses')->where('clinic_id', 41)->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status')->all());
        $this->assertSame(8, DB::table('diagnoses')->whereNotNull('examination_id')->count(), 'linked to the patient\'s demo examination');
        $this->assertSame(16, DB::table('diagnosis_events')->count(), '8 created plus 8 later moves');
        foreach (['created' => 8, 'confirmed' => 4, 'resolved' => 2, 'voided' => 2] as $event => $count) {
            $this->assertSame($count, AuditLog::where('action', 'diagnosis.'.$event)->count(), $event);
        }
        $this->assertSame(['console'], AuditLog::where('action', 'like', 'diagnosis.%')->pluck('source')->unique()->values()->all());
        $everything = json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()]);
        $this->assertStringNotContainsString('Demo diagnosis', $everything);
        foreach (['DENTAL_CARIES', 'PULPITIS', 'GINGIVITIS'] as $code) {
            $this->assertStringNotContainsString($code, $everything);
        }
    }

    public function test_demo_seeder_rolls_back_when_audit_storage_fails_and_is_in_the_demo_list(): void
    {
        $this->demoClinics();
        $this->callSeeder(DemoAppointmentSeeder::class);
        $this->callSeeder(DemoExaminationSeeder::class);
        DB::unprepared("CREATE TRIGGER fail_diagnosis_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'diagnosis.voided' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->callSeeder();
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertSame(0, DB::table('diagnoses')->count());
            $this->assertSame(0, DB::table('diagnosis_events')->count());
        }
        DB::unprepared('DROP TRIGGER fail_diagnosis_audit');

        $source = file_get_contents((new \ReflectionClass(DemoDataSeeder::class))->getFileName());
        $this->assertStringContainsString('DemoDiagnosisSeeder::class,', $source);
    }
}
