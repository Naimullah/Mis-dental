<?php

namespace Tests\Feature;

use App\Enums\ExaminationStatus;
use App\Models\Audit\AuditLog;
use App\Models\Examinations\Examination;
use App\Models\Examinations\ExaminationNoteVersion;
use App\Models\Users\User;
use Database\Seeders\Appointments\DemoAppointmentSeeder;
use Database\Seeders\ClinicRooms\DemoClinicRoomSeeder;
use Database\Seeders\DentistSchedules\DemoDentistScheduleSeeder;
use Database\Seeders\Examinations\DemoExaminationSeeder;
use Database\Seeders\LocaleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class ExaminationSchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    use BuildsExaminationFixtures;

    /**
     * @param  array<string, int>  $f
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function row(array $f, array $override = []): array
    {
        return $override + ['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'appointment_id' => null,
            'dentist_id' => $f['dentist'], 'chief_complaint' => 'Synthetic complaint', 'clinical_notes' => 'Synthetic note', 'examined_at' => '2026-12-19 04:00:00',
            'status' => 'draft', 'authored_locale_code' => null, 'created_by' => $f['user'], 'created_at' => '2026-12-19 04:00:00', 'updated_at' => '2026-12-19 04:00:00',
            'signed_at' => null, 'signed_by' => null];
    }

    /**
     * @param  array<string, int>  $f
     * @param  array<string, mixed>  $override
     */
    private function insert(array $f, array $override = []): int
    {
        return DB::table('examinations')->insertGetId($this->row($f, $override));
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
    private function sign(array $f, int $id): void
    {
        DB::table('examinations')->where('id', $id)->update(['status' => 'signed', 'signed_at' => '2026-12-19 05:00:00', 'signed_by' => $f['user']]);
    }

    public function test_replay_columns_indexes_factory_and_populated_rollback_refusal(): void
    {
        $migration = require database_path('migrations/findings/2026_12_17_170000_create_examinations_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('examinations'));
        $this->assertFalse(Schema::hasTable('examination_note_versions'));
        $migration->up();
        $this->assertSame(['id', 'clinic_id', 'branch_id', 'patient_id', 'appointment_id', 'dentist_id', 'chief_complaint', 'clinical_notes', 'examined_at',
            'status', 'authored_locale_code', 'created_by', 'created_at', 'updated_at', 'signed_at', 'signed_by'], Schema::getColumnListing('examinations'));
        $this->assertFalse(Schema::hasColumn('examinations', 'deleted_at'));
        $this->assertSame(['id', 'clinic_id', 'examination_id', 'version_no', 'status', 'dentist_id', 'chief_complaint', 'clinical_notes', 'examined_at',
            'authored_locale_code', 'saved_by', 'saved_at'], Schema::getColumnListing('examination_note_versions'));

        $indexes = collect(DB::select("PRAGMA index_list('examinations')"))->filter(fn ($i) => $i->unique)->map(
            fn ($i) => implode(',', array_column(DB::select("PRAGMA index_info('{$i->name}')"), 'name')))->all();
        foreach (['clinic_id,id', 'clinic_id,branch_id,id', 'clinic_id,patient_id,id', 'clinic_id,appointment_id'] as $columns) {
            $this->assertContains($columns, $indexes);
        }

        $f = $this->fixture(51, true);
        $draft = Examination::factory()->forBranch($f['clinic'], $f['branch'])->state(['patient_id' => $f['patient'], 'dentist_id' => $f['dentist'], 'created_by' => $f['user']])->create();
        $this->assertSame(ExaminationStatus::Draft, $draft->fresh()->status);
        $this->assertNull($draft->fresh()->signed_at);
        $json = $draft->fresh()->toArray();
        $this->assertArrayNotHasKey('chief_complaint', $json);
        $this->assertArrayNotHasKey('clinical_notes', $json);

        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_invalid_values_and_foreign_clinic_links_are_rejected(): void
    {
        $this->seed(LocaleSeeder::class);
        $f = $this->fixture(51, true);
        $other = $this->fixture(52, true, 'OTH');
        $appointment = $this->appointment($f);
        $foreignAppointment = $this->appointment($other);
        $secondBranch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);
        $branchAppointment = $this->appointment($f, 2, ['branch_id' => $secondBranch]);

        $this->insert($f);
        $this->insert($f, ['appointment_id' => $appointment]);
        foreach ([
            'chief_complaint' => ['', '   ', "bad\0text", str_repeat('x', 2001), null],
            'clinical_notes' => ['', "\t\n", "bad\0text", str_repeat('x', 8001), null],
            'examined_at' => ['2026-12-19', 'tomorrow', '2026-12-19T04:00:00', null],
            'status' => ['signed', 'amended', 'done', '', null],
            'created_at' => ['yesterday', null],
            'authored_locale_code' => ['zz-ZZ'],
            'signed_by' => [$f['user']],
            'signed_at' => ['2026-12-19 05:00:00'],
        ] as $field => $values) {
            foreach ($values as $value) {
                $this->reject(fn () => $this->insert($f, [$field => $value]));
            }
        }
        $this->reject(fn () => $this->insert($f, ['appointment_id' => $appointment]));
        $this->reject(fn () => $this->insert($f, ['patient_id' => $other['patient']]));
        $this->reject(fn () => $this->insert($f, ['dentist_id' => $other['dentist']]));
        $this->reject(fn () => $this->insert($f, ['branch_id' => $other['branch']]));
        $this->reject(fn () => $this->insert($f, ['appointment_id' => $foreignAppointment]));
        $this->reject(fn () => $this->insert($f, ['appointment_id' => $branchAppointment]));
        $this->reject(fn () => $this->insert($f, ['clinic_id' => 999]));
        $this->reject(fn () => $this->insert($f, ['created_by' => 999999]));
        $this->assertSame(2, DB::table('examinations')->count());

        $this->insert($f, ['chief_complaint' => str_repeat('x', 2000), 'clinical_notes' => str_repeat('y', 8000), 'authored_locale_code' => 'fa-AF']);
        $this->insert($f, ['chief_complaint' => "دندان درد\nدوم", 'clinical_notes' => 'x']);
        $this->assertSame(4, DB::table('examinations')->count());
    }

    public function test_status_moves_only_along_the_allowed_path_and_signed_text_changes_only_by_amending(): void
    {
        $f = $this->fixture(51, true);
        $id = $this->insert($f);
        $row = fn () => DB::table('examinations')->where('id', $id);

        $row()->update(['chief_complaint' => 'Edited draft', 'clinical_notes' => 'Edited note']);
        foreach (['amended'] as $bad) {
            $this->reject(fn () => $row()->update(['status' => $bad]));
        }
        $this->reject(fn () => $row()->update(['status' => 'signed']));
        $this->reject(fn () => $row()->update(['status' => 'signed', 'signed_at' => '2026-12-19 05:00:00']));
        $this->sign($f, $id);

        // Signed: nothing changes except by amending.
        foreach ([['chief_complaint' => 'Changed'], ['clinical_notes' => 'Changed'], ['examined_at' => '2026-12-19 06:00:00'], ['dentist_id' => $f['dentist'] + 1],
            ['appointment_id' => 1], ['authored_locale_code' => 'fa-AF'], ['signed_at' => '2026-12-19 07:00:00'], ['signed_by' => $f['user'] + 1]] as $change) {
            $this->reject(fn () => $row()->update($change));
        }
        $this->reject(fn () => $row()->update(['status' => 'draft', 'signed_at' => null, 'signed_by' => null]));
        $row()->update(['updated_at' => '2026-12-19 05:30:00']);

        $row()->update(['status' => 'amended', 'clinical_notes' => 'Amended note', 'updated_at' => '2026-12-19 06:00:00']);
        $row()->update(['status' => 'amended', 'chief_complaint' => 'Amended again', 'updated_at' => '2026-12-19 06:30:00']);
        foreach (['draft', 'signed'] as $bad) {
            $this->reject(fn () => $row()->update(['status' => $bad]));
        }
        $this->reject(fn () => $row()->update(['signed_by' => $f['user'] + 1]));
        $this->reject(fn () => $row()->update(['status' => 'amended', 'signed_at' => null, 'signed_by' => null]));
        $this->assertSame('amended', $row()->value('status'));
    }

    public function test_identity_is_fixed_and_nothing_can_be_deleted(): void
    {
        $f = $this->fixture(51, true);
        $other = $this->fixture(52, true, 'OTH');
        $id = $this->insert($f);
        foreach ([['id' => 999], ['clinic_id' => 52], ['branch_id' => $other['branch']], ['patient_id' => $f['patient2']], ['created_by' => $other['user']],
            ['created_at' => '2026-01-01 00:00:00']] as $change) {
            $this->reject(fn () => DB::table('examinations')->where('id', $id)->update($change));
        }
        $this->reject(fn () => DB::table('examinations')->where('id', $id)->delete());
        $this->sign($f, $id);
        $this->reject(fn () => DB::table('examinations')->where('id', $id)->delete());
        $this->reject(fn () => DB::table('examinations')->insert($this->row($f, ['id' => $id])));
        $this->assertSame(1, DB::table('examinations')->count());
    }

    public function test_note_versions_are_ordered_tied_to_their_clinic_and_never_changed(): void
    {
        $f = $this->fixture(51, true);
        $other = $this->fixture(52, true, 'OTH');
        $id = $this->insert($f);
        $version = fn (array $over = []) => $over + ['clinic_id' => 51, 'examination_id' => $id, 'version_no' => 1, 'status' => 'signed', 'dentist_id' => $f['dentist'],
            'chief_complaint' => 'Synthetic complaint', 'clinical_notes' => 'Synthetic note', 'examined_at' => '2026-12-19 04:00:00', 'authored_locale_code' => null,
            'saved_by' => $f['user'], 'saved_at' => '2026-12-19 05:00:00'];

        $this->reject(fn () => DB::table('examination_note_versions')->insert($version(['version_no' => 2, 'status' => 'amended'])));
        $this->reject(fn () => DB::table('examination_note_versions')->insert($version(['status' => 'amended'])));
        $this->reject(fn () => DB::table('examination_note_versions')->insert($version(['version_no' => 0])));
        $this->reject(fn () => DB::table('examination_note_versions')->insert($version(['clinic_id' => 52])));
        $this->reject(fn () => DB::table('examination_note_versions')->insert($version(['dentist_id' => $other['dentist']])));
        $this->reject(fn () => DB::table('examination_note_versions')->insert($version(['chief_complaint' => ''])));
        $this->reject(fn () => DB::table('examination_note_versions')->insert($version(['saved_at' => 'later'])));
        DB::table('examination_note_versions')->insert($version());
        $this->reject(fn () => DB::table('examination_note_versions')->insert($version()));
        $this->reject(fn () => DB::table('examination_note_versions')->insert($version(['version_no' => 3, 'status' => 'amended'])));
        $this->reject(fn () => DB::table('examination_note_versions')->insert($version(['version_no' => 2])));
        DB::table('examination_note_versions')->insert($version(['version_no' => 2, 'status' => 'amended', 'clinical_notes' => 'Amended']));

        $this->reject(fn () => DB::table('examination_note_versions')->where('version_no', 1)->update(['clinical_notes' => 'Rewritten']));
        $this->reject(fn () => DB::table('examination_note_versions')->where('version_no', 2)->delete());
        $this->assertSame(['Synthetic note', 'Amended'], DB::table('examination_note_versions')->orderBy('version_no')->pluck('clinical_notes')->all());
        $this->assertSame(2, ExaminationNoteVersion::query()->count());
        $this->assertArrayNotHasKey('clinical_notes', ExaminationNoteVersion::query()->first()->toArray());
    }

    public function test_factory_states_keep_the_same_versions_the_service_keeps(): void
    {
        $f = $this->fixture(51, true);
        $base = ['patient_id' => $f['patient'], 'dentist_id' => $f['dentist'], 'created_by' => $f['user']];
        $make = fn () => Examination::factory()->forBranch($f['clinic'], $f['branch'])->state($base);

        $signed = $make()->signed($f['user'])->create();
        $amended = $make()->amended($f['user'])->create();
        $this->assertSame([ExaminationStatus::Signed, ExaminationStatus::Amended], [$signed->fresh()->status, $amended->fresh()->status]);
        $this->assertSame([1], DB::table('examination_note_versions')->where('examination_id', $signed->id)->pluck('version_no')->all());
        $this->assertSame([1, 2], DB::table('examination_note_versions')->where('examination_id', $amended->id)->orderBy('version_no')->pluck('version_no')->all());
        $this->assertSame($f['user'], $signed->fresh()->signed_by);
        $this->assertCount(2, $amended->versions);
        $this->assertTrue(ExaminationStatus::Signed->canBecome(ExaminationStatus::Amended));
        $this->assertFalse(ExaminationStatus::Amended->canBecome(ExaminationStatus::Signed));
        $this->assertFalse(ExaminationStatus::Draft->canBecome(ExaminationStatus::Amended));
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

    private function callSeeder(string $class = DemoExaminationSeeder::class): void
    {
        app()->call($class.'@run');
    }

    public function test_demo_seeder_is_idempotent_audited_without_clinical_text_and_skips_missing_data(): void
    {
        $this->callSeeder();
        $this->assertSame(0, DB::table('examinations')->count());

        $this->demoClinics();
        $this->fixture(43, true, 'OTH');
        $this->callSeeder(DemoAppointmentSeeder::class);
        $this->callSeeder();
        $this->callSeeder();

        $this->assertSame(6, DB::table('examinations')->count());
        $this->assertSame(0, DB::table('examinations')->where('clinic_id', 43)->count());
        $this->assertSame(['amended', 'draft', 'signed'], DB::table('examinations')->where('clinic_id', 41)->orderBy('status')->pluck('status')->all());
        $this->assertSame(0, DB::table('examinations')->whereNull('appointment_id')->count(), 'all examinations link to their demo appointment');
        $this->assertSame(3, DB::table('examination_note_versions')->where('clinic_id', 41)->count());
        $this->assertSame([1, 2], DB::table('examination_note_versions')->join('examinations', 'examinations.id', '=', 'examination_note_versions.examination_id')
            ->where('examinations.clinic_id', 41)->where('examinations.status', 'amended')->orderBy('version_no')->pluck('version_no')->all());
        $this->assertEquals(['draft' => [null, null], 'signed' => [true, true], 'amended' => [true, true]],
            DB::table('examinations')->where('clinic_id', 41)->get()->mapWithKeys(fn ($r) => [$r->status => [$r->signed_at === null ? null : true, $r->signed_by === null ? null : true]])->all());

        foreach (['created' => 6, 'signed' => 4, 'amended' => 2] as $event => $count) {
            $this->assertSame($count, AuditLog::where('action', 'examination.'.$event)->count(), $event);
        }
        $this->assertSame(['console'], AuditLog::where('action', 'like', 'examination.%')->pluck('source')->unique()->values()->all());
        $everything = json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Demo complaint', $everything);
        $this->assertStringNotContainsString('Demo clinical note', $everything);
    }

    public function test_demo_seeder_rolls_back_when_audit_storage_fails_and_is_in_the_demo_list(): void
    {
        $this->demoClinics();
        DB::unprepared("CREATE TRIGGER fail_examination_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'examination.signed' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->callSeeder();
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertSame(0, DB::table('examinations')->count());
            $this->assertSame(0, DB::table('examination_note_versions')->count());
        }
        DB::unprepared('DROP TRIGGER fail_examination_audit');

        $source = file_get_contents(database_path('seeders/DemoDataSeeder.php'));
        $this->assertIsString($source);
        $this->assertStringContainsString('DemoExaminationSeeder::class,', $source);
    }
}
