<?php

namespace Tests\Feature;

use App\Enums\DentistScheduleStatus;
use App\Models\Audit\AuditLog;
use App\Models\ClinicRooms\ClinicRoom;
use App\Models\DentistSchedules\DentistSchedule;
use App\Services\Audit\AuditTrail;
use Database\Seeders\ClinicRooms\DemoClinicRoomSeeder;
use Database\Seeders\DentistSchedules\DemoDentistScheduleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DentistScheduleSchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    /** @return array{clinic: int, branch: int, dentist: int} */
    private function fixture(int $clinic, string $branchCode = 'MAIN', bool $main = false): array
    {
        $this->ensureClinic($clinic);
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => $branchCode, 'name' => 'Test', 'is_main_branch' => $main ? 1 : 0, 'status' => 'draft']);
        $dentist = $this->dentist($clinic);
        DB::table('dentist_branch_assignments')->insert(['clinic_id' => $clinic, 'dentist_id' => $dentist, 'branch_id' => $branch, 'starts_on' => '2026-01-01', 'status' => 'active']);

        return ['clinic' => $clinic, 'branch' => $branch, 'dentist' => $dentist];
    }

    private function dentist(int $clinic): int
    {
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        $type = DB::table('license_types')->where(['country_code' => 'AF', 'code' => 'DDS'])->value('id')
            ?? DB::table('license_types')->insertGetId(['country_code' => 'AF', 'code' => 'DDS', 'name' => 'Dentist license', 'applies_to' => 'practitioner']);
        $department = DB::table('departments')->insertGetId(['clinic_id' => $clinic, 'name' => 'Dental']);
        $position = DB::table('positions')->insertGetId(['clinic_id' => $clinic, 'department_id' => $department, 'title' => 'Dentist']);
        $employee = DB::table('employees')->insertGetId(['clinic_id' => $clinic, 'employee_no' => 'E-1', 'department_id' => $department,
            'position_id' => $position, 'first_name' => 'Demo', 'last_name' => 'Dentist', 'hire_date' => '2026-01-01',
            'employment_type' => 'permanent', 'status' => 'active']);

        return DB::table('dentists')->insertGetId(['clinic_id' => $clinic, 'employee_id' => $employee, 'professional_registration_no' => 'DEMO-DENT-'.$clinic,
            'license_country_code' => 'AF', 'license_type_id' => $type, 'professional_status' => 'active']);
    }

    /** @param array{clinic: int, branch: int, dentist: int} $f */
    private function row(array $f, array $override = []): array
    {
        return $override + ['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'dentist_id' => $f['dentist'], 'weekday' => 1,
            'starts_at_local' => '08:00', 'ends_at_local' => '12:00', 'slot_minutes' => 30, 'effective_from' => '2026-01-01', 'status' => 'inactive'];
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

    public function test_replay_indexes_factory_defaults_and_populated_rollback_refusal(): void
    {
        $migration = require database_path('migrations/appointments/2026_12_17_090000_create_dentist_schedules_table.php');
        $migration->down();
        $migration->up();
        $this->assertTrue(Schema::hasIndex('dentist_schedules', ['clinic_id', 'id'], 'unique'));
        $this->assertTrue(Schema::hasIndex('dentist_schedules', ['clinic_id', 'branch_id', 'dentist_id']));
        $this->assertTrue(Schema::hasIndex('dentist_schedules', ['dentist_id', 'weekday', 'status']));

        $f = $this->fixture(61);
        $schedule = DentistSchedule::factory()->forDentist($f['clinic'], $f['branch'], $f['dentist'])->create();
        $fresh = $schedule->fresh();
        $this->assertSame(DentistScheduleStatus::Inactive, $fresh->status);
        $this->assertSame(1, $fresh->weekday);
        $this->assertSame('08:00', $fresh->starts_at_local);
        $this->assertNull($fresh->room_id);
        $this->assertNull($fresh->deleted_at);

        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    public function test_keys_are_restrictive_and_tenant_safe_including_the_room_in_the_same_branch(): void
    {
        $a = $this->fixture(61);
        $b = $this->fixture(62);
        $second = DB::table('clinic_branches')->insertGetId(['clinic_id' => 61, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);
        $room = fn (int $clinic, int $branch, string $code) => DB::table('clinic_rooms')->insertGetId(['clinic_id' => $clinic,
            'branch_id' => $branch, 'code' => $code, 'name' => 'Synthetic room', 'room_type' => 'TREATMENT']);
        $own = $room(61, $a['branch'], 'R1');
        $sibling = $room(61, $second, 'R2');
        $foreign = $room(62, $b['branch'], 'R3');

        DB::table('dentist_schedules')->insert($this->row($a, ['room_id' => $own]));
        DB::table('dentist_schedules')->insert($this->row($a, ['weekday' => 2]));
        $this->reject(fn () => DB::table('dentist_schedules')->insert($this->row($a, ['weekday' => 3, 'room_id' => $sibling])));
        $this->reject(fn () => DB::table('dentist_schedules')->insert($this->row($a, ['weekday' => 3, 'room_id' => $foreign])));
        $this->reject(fn () => DB::table('dentist_schedules')->insert($this->row($a, ['weekday' => 3, 'dentist_id' => $b['dentist']])));
        $this->reject(fn () => DB::table('dentist_schedules')->insert($this->row($a, ['weekday' => 3, 'branch_id' => $b['branch']])));
        $this->reject(fn () => DB::table('dentist_schedules')->insert($this->row($a, ['weekday' => 3, 'clinic_id' => 999])));
        $this->reject(fn () => DB::table('dentists')->where('id', $a['dentist'])->delete());
        $this->reject(fn () => DB::table('clinic_rooms')->where('id', $own)->delete());
        $this->reject(fn () => DB::table('clinic_branches')->where('id', $a['branch'])->delete());
    }

    public function test_field_bounds(): void
    {
        $f = $this->fixture(61);
        $bad = [
            ['weekday' => 0], ['weekday' => 8], ['weekday' => '1x'],
            ['starts_at_local' => '8:00'], ['starts_at_local' => '24:00'], ['starts_at_local' => '08:60'], ['ends_at_local' => '12:00:00'],
            ['starts_at_local' => '12:00', 'ends_at_local' => '12:00'], ['starts_at_local' => '13:00', 'ends_at_local' => '12:00'],
            ['slot_minutes' => 0], ['slot_minutes' => 4], ['slot_minutes' => 125], ['slot_minutes' => 7], ['slot_minutes' => 25],
            ['effective_from' => '2026-13-01'], ['effective_from' => '26-01-01'], ['effective_to' => '2025-12-31'], ['effective_to' => 'soon'],
            ['status' => 'paused'], ['status' => 'ACTIVE'], ['status' => null],
        ];
        foreach ($bad as $i => $override) {
            $this->reject(fn () => DB::table('dentist_schedules')->insert($this->row($f, $override + ['weekday' => 1 + $i % 7])));
        }
        DB::table('dentist_schedules')->insert($this->row($f, ['slot_minutes' => 120, 'ends_at_local' => '10:00', 'effective_to' => '2026-01-01']));
        DB::table('dentist_schedules')->insert($this->row($f, ['weekday' => 7, 'starts_at_local' => '00:00', 'ends_at_local' => '23:55', 'slot_minutes' => 5, 'effective_from' => '2028-02-29']));
        $this->assertSame(2, DB::table('dentist_schedules')->count());
    }

    public function test_overlapping_active_periods_are_rejected_across_branches_but_touching_inactive_and_archived_are_allowed(): void
    {
        $f = $this->fixture(61);
        $other = DB::table('clinic_branches')->insertGetId(['clinic_id' => 61, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);
        $insert = fn (array $o) => DB::table('dentist_schedules')->insert($this->row($f, $o));
        $insert(['status' => 'active', 'effective_to' => '2026-06-30']);

        $this->reject(fn () => $insert(['status' => 'active', 'starts_at_local' => '11:00', 'ends_at_local' => '13:00']));
        $this->reject(fn () => $insert(['status' => 'active', 'starts_at_local' => '07:00', 'ends_at_local' => '09:00', 'slot_minutes' => 60]));
        $this->reject(fn () => $insert(['status' => 'active', 'starts_at_local' => '09:00', 'ends_at_local' => '10:00', 'effective_from' => '2026-06-30']));
        $this->reject(fn () => $insert(['status' => 'active', 'branch_id' => $other, 'effective_from' => '2025-01-01', 'effective_to' => '2026-01-01']));

        $insert(['status' => 'active', 'starts_at_local' => '12:00', 'ends_at_local' => '16:00']);
        $insert(['status' => 'active', 'starts_at_local' => '08:00', 'ends_at_local' => '12:00', 'effective_from' => '2026-07-01']);
        $insert(['status' => 'active', 'weekday' => 2]);
        $insert(['status' => 'inactive', 'starts_at_local' => '09:00', 'ends_at_local' => '10:00', 'effective_to' => '2026-06-30']);
        $this->assertSame(5, DB::table('dentist_schedules')->count());

        $inactive = DB::table('dentist_schedules')->where('starts_at_local', '09:00')->value('id');
        $this->reject(fn () => DB::table('dentist_schedules')->where('id', $inactive)->update(['status' => 'active']));
        $first = DB::table('dentist_schedules')->where(['weekday' => 1, 'starts_at_local' => '08:00', 'effective_from' => '2026-01-01'])->value('id');
        DB::table('dentist_schedules')->where('id', $first)->update(['status' => 'inactive']);
        DB::table('dentist_schedules')->where('id', $inactive)->update(['status' => 'active']);
        $this->reject(fn () => DB::table('dentist_schedules')->where('id', $first)->update(['status' => 'active']));
        $this->reject(fn () => DB::table('dentist_schedules')->where('id', $inactive)->update(['starts_at_local' => '11:00', 'ends_at_local' => '13:00']));

        DB::table('dentist_schedules')->where('id', $inactive)->update(['status' => 'inactive', 'deleted_at' => now()]);
        DB::table('dentist_schedules')->where('id', $first)->update(['status' => 'active']);
    }

    public function test_identity_is_fixed_rows_are_never_deleted_and_editable_fields_change(): void
    {
        $f = $this->fixture(61);
        $g = $this->fixture(62);
        $schedule = DentistSchedule::factory()->forDentist($f['clinic'], $f['branch'], $f['dentist'])->create();
        $id = $schedule->id;
        $update = fn (array $values) => fn () => DB::table('dentist_schedules')->where('id', $id)->update($values);

        $this->reject($update(['clinic_id' => 62]));
        $this->reject($update(['branch_id' => $g['branch']]));
        $this->reject($update(['dentist_id' => $g['dentist']]));
        $this->reject($update(['weekday' => 2]));
        $this->reject($update(['id' => $id + 100]));
        $this->reject($update(['created_at' => '2000-01-01 00:00:00']));
        $this->reject(fn () => DB::table('dentist_schedules')->where('id', $id)->delete());
        $this->reject(fn () => DentistSchedule::query()->whereKey($id)->forceDelete());

        $schedule->fill(['starts_at_local' => '09:00', 'ends_at_local' => '11:00', 'slot_minutes' => 20, 'effective_to' => '2026-12-31']);
        $schedule->save();
        $this->assertSame('09:00', $schedule->fresh()->starts_at_local);
        $this->assertSame(20, $schedule->fresh()->slot_minutes);

        $schedule->fill(['status' => 'active', 'weekday' => 5, 'branch_id' => $g['branch']]);
        $this->assertSame([], array_intersect(['status', 'weekday', 'branch_id'], array_keys($schedule->getDirty())));
        $this->assertSame(1, $schedule->fresh()->weekday);
    }

    public function test_archived_rows_are_inactive_and_restore_only_inactive(): void
    {
        $f = $this->fixture(61);
        $id = DB::table('dentist_schedules')->insertGetId($this->row($f, ['status' => 'active']));
        $row = fn () => DB::table('dentist_schedules')->where('id', $id);

        $this->reject(fn () => $row()->update(['deleted_at' => now()]));
        $row()->update(['status' => 'inactive', 'deleted_at' => now()]);
        $this->reject(fn () => $row()->update(['status' => 'active']));
        $this->reject(fn () => $row()->update(['status' => 'active', 'deleted_at' => null]));
        $row()->update(['deleted_at' => null]);
        $this->assertSame('inactive', $row()->value('status'));
        $this->assertNull($row()->value('deleted_at'));
    }

    private function demoClinics(): void
    {
        foreach ([['DEMO-KABUL', 41], ['DEMO-HERAT', 42]] as [$code, $id]) {
            $this->fixture($id, 'MAIN', true);
            DB::table('clinics')->where('id', $id)->update(['code' => $code]);
        }
    }

    public function test_demo_seeder_is_idempotent_audited_without_text_and_skips_missing_or_misfit_data(): void
    {
        $this->callSeeder();
        $this->assertSame(0, DB::table('dentist_schedules')->count());

        $this->demoClinics();
        $this->fixture(43, 'MAIN', true);
        $kabulBranch = (int) DB::table('clinic_branches')->where('clinic_id', 41)->value('id');
        DB::table('clinic_branches')->insert(['clinic_id' => 41, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);
        DB::table('branch_working_hours')->insert(['clinic_id' => 41, 'branch_id' => $kabulBranch, 'weekday' => 5, 'shift_no' => 1,
            'opens_at' => '09:00', 'closes_at' => '12:00', 'created_at' => now()]);

        app()->call([app(DemoClinicRoomSeeder::class), 'run']);
        $this->callSeeder();
        $this->callSeeder();

        $this->assertSame(12 + 10, DB::table('dentist_schedules')->count());
        $this->assertSame(0, DB::table('dentist_schedules')->where('clinic_id', 43)->count());
        $this->assertSame(0, DB::table('dentist_schedules')->where('weekday', 5)->count());
        $this->assertSame(2, DB::table('dentist_schedules')->where('status', 'inactive')->count());
        $this->assertSame(0, DB::table('dentist_schedules')->where('clinic_id', 41)->where('weekday', 6)->where('starts_at_local', '08:00')->count());
        $this->assertSame(1, DB::table('dentist_schedules')->where('clinic_id', 41)->where('weekday', 4)->where('starts_at_local', '09:00')->count());
        $this->assertSame(
            DB::table('clinic_rooms')->where(['clinic_id' => 42, 'code' => 'ROOM-01'])->value('id'),
            DB::table('dentist_schedules')->where(['clinic_id' => 42, 'weekday' => 1, 'starts_at_local' => '08:00'])->value('room_id'),
        );
        $this->assertSame(0, DB::table('dentist_schedules')->where('weekday', 4)->where('status', 'inactive')->whereNotNull('room_id')->count());
        $this->assertSame(0, DB::table('dentist_schedules')->where('weekday', 5)->whereNotNull('id')->count());

        DentistSchedule::query()->where('clinic_id', 42)->where('status', 'inactive')->delete();
        $this->callSeeder();
        $this->assertSame(22, DentistSchedule::withTrashed()->count());

        $logs = AuditLog::where('entity_type', 'dentist_schedule')->get();
        $this->assertCount(22, $logs);
        foreach ($logs as $log) {
            $this->assertSame('dentist_schedule.created', $log->action);
            $this->assertSame('console', $log->source);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->assertSame(8, ClinicRoom::count());
    }

    public function test_seeder_works_without_rooms_rolls_back_on_failed_audit_and_refuses_production(): void
    {
        $this->demoClinics();
        DB::unprepared("CREATE TRIGGER fail_schedule_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'dentist_schedule.created' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->callSeeder();
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertSame(0, DB::table('dentist_schedules')->count());
        }
        DB::unprepared('DROP TRIGGER fail_schedule_audit');

        $this->callSeeder();
        $this->assertSame(24, DB::table('dentist_schedules')->count());
        $this->assertSame(0, DB::table('dentist_schedules')->whereNotNull('room_id')->count());

        $this->app['env'] = 'production';
        $this->expectException(\RuntimeException::class);
        $this->callSeeder();
    }

    private function callSeeder(): void
    {
        app()->call([app(DemoDentistScheduleSeeder::class), 'run']);
    }
}
