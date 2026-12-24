<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Models\Appointments\Appointment;
use App\Models\Appointments\AppointmentEvent;
use App\Models\Users\User;
use Database\Seeders\Appointments\DemoAppointmentSeeder;
use Database\Seeders\ClinicRooms\DemoClinicRoomSeeder;
use Database\Seeders\DentistSchedules\DemoDentistScheduleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

class AppointmentEventSchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    /** @return array<string, int> */
    private function fixture(int $clinic, bool $main = false, string $branchCode = 'MAIN'): array
    {
        $this->ensureClinic($clinic);
        $user = User::factory()->create()->id;
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => $branchCode, 'name' => 'Test', 'is_main_branch' => $main ? 1 : 0, 'status' => 'draft']);
        $now = now()->format('Y-m-d H:i:s');
        $patientNo = 0;
        $patients = [];
        foreach ([1, 2, 3] as $n) {
            $patients[] = DB::table('patients')->insertGetId(['clinic_id' => $clinic, 'patient_no' => sprintf('PT-%06d', ++$patientNo), 'registered_at_branch_id' => $branch,
                'first_name' => 'Demo', 'last_name' => 'Patient'.$n, 'birth_date_precision' => 'unknown', 'status' => 'active',
                'created_by' => $user, 'created_at' => $now, 'updated_at' => $now]);
        }
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        $type = DB::table('license_types')->where(['country_code' => 'AF', 'code' => 'DDS'])->value('id')
            ?? DB::table('license_types')->insertGetId(['country_code' => 'AF', 'code' => 'DDS', 'name' => 'Dentist license', 'applies_to' => 'practitioner']);
        $department = DB::table('departments')->insertGetId(['clinic_id' => $clinic, 'name' => 'Dental']);
        $position = DB::table('positions')->insertGetId(['clinic_id' => $clinic, 'department_id' => $department, 'title' => 'Dentist']);
        $employee = DB::table('employees')->insertGetId(['clinic_id' => $clinic, 'employee_no' => 'E-1', 'department_id' => $department,
            'position_id' => $position, 'first_name' => 'Demo', 'last_name' => 'Dentist', 'hire_date' => '2026-01-01', 'employment_type' => 'permanent', 'status' => 'active']);
        $dentist = DB::table('dentists')->insertGetId(['clinic_id' => $clinic, 'employee_id' => $employee, 'professional_registration_no' => 'DEMO-DENT-'.$clinic,
            'license_country_code' => 'AF', 'license_type_id' => $type, 'professional_status' => 'active']);
        DB::table('dentist_branch_assignments')->insert(['clinic_id' => $clinic, 'dentist_id' => $dentist, 'branch_id' => $branch, 'starts_on' => '2026-01-01', 'status' => 'active']);
        $service = DB::table('clinic_services')->insertGetId(['clinic_id' => $clinic, 'code' => 'SVC-'.$clinic, 'display_name' => 'Service', 'default_duration_minutes' => 30, 'is_active' => 1]);
        $room = DB::table('clinic_rooms')->insertGetId(['clinic_id' => $clinic, 'branch_id' => $branch, 'code' => 'ROOM-01', 'name' => 'Room', 'room_type' => 'TREATMENT']);

        return ['clinic' => $clinic, 'branch' => $branch, 'patient' => $patients[0], 'patient2' => $patients[1], 'patient3' => $patients[2],
            'dentist' => $dentist, 'service' => $service, 'room' => $room, 'user' => $user];
    }

    private int $counter = 0;

    /** @var array<string, int> */
    private array $made = [];

    /** @param array<string, int> $f */
    private function row(array $f, array $override = []): array
    {
        $this->counter++;

        return $override + ['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $f['patient'], 'dentist_id' => $f['dentist'],
            'room_id' => null, 'clinic_service_id' => $f['service'], 'appointment_no' => sprintf('AP-%06d', $this->counter),
            'starts_at' => '2026-12-19 04:00:00', 'ends_at' => '2026-12-19 04:30:00', 'status' => 'confirmed', 'source' => 'staff',
            'pending_expires_at' => null, 'reason' => null, 'created_by' => $f['user'], 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'];
    }

    private function insert(array $f, array $override = []): int
    {
        return DB::table('appointments')->insertGetId($this->row($f, $override));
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
    private function event(array $f, int $appointment, ?string $from, string $to, array $override = []): int
    {
        return DB::table('appointment_events')->insertGetId($override + ['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'appointment_id' => $appointment,
            'previous_status' => $from, 'new_status' => $to, 'actor_user_id' => $f['user'], 'occurred_at' => '2026-12-18 08:00:00', 'note' => null]);
    }

    public function test_replay_indexes_factory_and_populated_rollback_refusal(): void
    {
        $migration = require database_path('migrations/appointments/2026_12_17_110000_create_appointment_events_table.php');
        $migration->down();
        $migration->up();
        foreach ([['clinic_id'], ['clinic_id', 'appointment_id', 'occurred_at'], ['actor_user_id'], ['clinic_id', 'branch_id', 'occurred_at']] as $columns) {
            $this->assertTrue(Schema::hasIndex('appointment_events', $columns), implode(',', $columns));
        }

        $f = $this->fixture(61);
        $appointment = $this->insert($f);
        $event = AppointmentEvent::factory()->forAppointment(61, $f['branch'], $appointment, $f['user'])->state(['note' => 'private'])->create();
        $fresh = $event->fresh();
        $this->assertNull($fresh->previous_status);
        $this->assertSame(AppointmentStatus::Confirmed, $fresh->new_status);
        $this->assertSame('2026-12-18 08:00:00', $fresh->occurred_at->format('Y-m-d H:i:s'));
        $this->assertArrayNotHasKey('note', $fresh->toArray());
        $this->assertSame($appointment, $fresh->appointment->id);

        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    public function test_keys_are_restrictive_and_tenant_safe(): void
    {
        $a = $this->fixture(61, false, 'BRA');
        $b = $this->fixture(62, false, 'BRB');
        $sibling = DB::table('clinic_branches')->insertGetId(['clinic_id' => 61, 'code' => 'SIB', 'name' => 'Sibling', 'status' => 'draft']);
        $appointment = $this->insert($a);
        $other = $this->insert($b, ['appointment_no' => 'AP-000777']);

        foreach ([
            ['clinic_id' => 62], ['branch_id' => $b['branch']], ['branch_id' => $sibling], ['appointment_id' => $other], ['appointment_id' => 99999],
            ['actor_user_id' => 99999], ['clinic_id' => 999],
        ] as $override) {
            $this->reject(fn () => $this->event($a, $appointment, null, 'confirmed', $override));
        }
        $this->event($a, $appointment, null, 'confirmed');
        $this->reject(fn () => DB::table('appointments')->where('id', $appointment)->delete());
        $this->reject(fn () => DB::table('users')->where('id', $a['user'])->delete());
        $this->assertSame(1, DB::table('appointment_events')->count());
    }

    public function test_field_bounds(): void
    {
        $f = $this->fixture(61);
        $day = fn (int $n) => ['starts_at' => sprintf('2026-12-%02d 04:00:00', $n), 'ends_at' => sprintf('2026-12-%02d 04:30:00', $n)];
        foreach ([
            ['new_status' => 'paused'], ['new_status' => 'Confirmed'], ['new_status' => null], ['previous_status' => 'paused'], ['previous_status' => 'confirmed'],
            ['occurred_at' => '2026-12-18'], ['occurred_at' => '2026-12-18T08:00:00'], ['occurred_at' => null],
            ['note' => ''], ['note' => str_repeat('a', 501)], ['note' => "a\0b"], ['actor_user_id' => null],
        ] as $i => $override) {
            $appointment = $this->insert($f, $day(2 + $i));
            $this->reject(fn () => $this->event($f, $appointment, null, 'confirmed', $override));
        }
        $appointment = $this->insert($f, $day(20));
        $this->event($f, $appointment, null, 'confirmed', ['note' => str_repeat('a', 500)]);
        $this->assertSame(1, DB::table('appointment_events')->count());
    }

    public function test_first_events_chain_and_moves_follow_the_appointment(): void
    {
        $f = $this->fixture(61);
        $day = fn (int $n) => ['starts_at' => sprintf('2026-12-%02d 04:00:00', $n), 'ends_at' => sprintf('2026-12-%02d 04:30:00', $n)];

        // A booking event must name a first state and match the appointment.
        $a = $this->insert($f, $day(2));
        $this->reject(fn () => $this->event($f, $a, null, 'completed'));
        $this->reject(fn () => $this->event($f, $a, null, 'pending'));
        $this->event($f, $a, null, 'confirmed');
        $this->reject(fn () => $this->event($f, $a, null, 'confirmed'));
        $this->reject(fn () => $this->event($f, $a, 'confirmed', 'arrived'));

        // The event must follow the appointment's change, in order, along allowed moves only.
        DB::table('appointments')->where('id', $a)->update(['status' => 'arrived']);
        $this->reject(fn () => $this->event($f, $a, 'pending', 'arrived'));
        $this->reject(fn () => $this->event($f, $a, null, 'arrived'));
        $this->event($f, $a, 'confirmed', 'arrived');
        DB::table('appointments')->where('id', $a)->update(['status' => 'in_treatment']);
        $this->event($f, $a, 'arrived', 'in_treatment');
        DB::table('appointments')->where('id', $a)->update(['status' => 'completed']);
        $this->reject(fn () => $this->event($f, $a, 'in_treatment', 'completed', ['appointment_id' => $a, 'new_status' => 'cancelled']));
        $this->event($f, $a, 'in_treatment', 'completed');
        $this->assertSame(['confirmed', 'arrived', 'in_treatment', 'completed'], DB::table('appointment_events')->where('appointment_id', $a)->orderBy('id')->pluck('new_status')->all());

        $this->assertSame(4, DB::table('appointment_events')->where('appointment_id', $a)->count());
    }

    public function test_events_cannot_be_changed_or_deleted_and_the_model_agrees(): void
    {
        $f = $this->fixture(61);
        $appointment = $this->insert($f);
        $id = $this->event($f, $appointment, null, 'confirmed');

        foreach ([['note' => 'edited'], ['new_status' => 'arrived'], ['actor_user_id' => $f['user']], ['occurred_at' => '2026-12-19 00:00:00'], ['clinic_id' => 62]] as $values) {
            $this->reject(fn () => DB::table('appointment_events')->where('id', $id)->update($values));
        }
        $this->reject(fn () => DB::table('appointment_events')->where('id', $id)->delete());
        $this->reject(fn () => DB::table('appointment_events')->delete());

        $model = AppointmentEvent::query()->findOrFail($id);
        $model->note = 'edited';
        try {
            $model->save();
            $this->fail('Expected the model to refuse an update.');
        } catch (LogicException) {
            $this->assertNull(DB::table('appointment_events')->where('id', $id)->value('note'));
        }
        $this->expectException(LogicException::class);
        $model->delete();
    }

    public function test_existing_appointments_get_one_baseline_event_when_the_table_is_created(): void
    {
        $f = $this->fixture(61);
        $done = $this->insert($f, ['starts_at' => '2026-12-20 04:00:00', 'ends_at' => '2026-12-20 04:30:00']);
        DB::table('appointments')->where('id', $done)->update(['status' => 'arrived']);
        DB::table('appointments')->where('id', $done)->update(['status' => 'in_treatment']);
        DB::table('appointments')->where('id', $done)->update(['status' => 'completed']);
        $this->insert($f, ['starts_at' => '2026-12-21 04:00:00', 'ends_at' => '2026-12-21 04:30:00']);

        $migration = require database_path('migrations/appointments/2026_12_17_110000_create_appointment_events_table.php');
        $migration->down();
        $migration->up();

        $rows = DB::table('appointment_events')->get();
        $this->assertCount(2, $rows);
        $baseline = $rows->firstWhere('appointment_id', $done);
        $this->assertNull($baseline->previous_status);
        $this->assertSame('completed', $baseline->new_status);
        $this->assertSame('Baseline before event recording', $baseline->note);
        $this->assertSame($f['user'], (int) $baseline->actor_user_id);
        // Later changes continue from the baseline.
        $open = (int) DB::table('appointments')->where('status', 'confirmed')->value('id');
        $this->reject(fn () => $this->event($f, $open, null, 'confirmed'));
        DB::table('appointments')->where('id', $open)->update(['status' => 'arrived']);
        $this->event($f, $open, 'confirmed', 'arrived');
        $this->assertSame(3, DB::table('appointment_events')->count());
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

    public function test_demo_seeder_writes_the_full_chain_for_each_appointment_without_text(): void
    {
        $this->demoClinics();
        app()->call([app(DemoAppointmentSeeder::class), 'run']);
        app()->call([app(DemoAppointmentSeeder::class), 'run']);

        $this->assertSame(16, Appointment::count());
        // Per clinic: 4 + 3 + 1 + 1 + 1 + 2 + 2 + 2 = 16 events.
        $this->assertSame(32, DB::table('appointment_events')->count());
        foreach (Appointment::all() as $appointment) {
            $events = DB::table('appointment_events')->where('appointment_id', $appointment->id)->orderBy('id')->get();
            $this->assertNull($events->first()->previous_status);
            $this->assertSame($appointment->status->value, $events->last()->new_status);
            $this->assertSame($events->pluck('new_status')->slice(0, -1)->values()->all(), $events->pluck('previous_status')->slice(1)->values()->all());
        }
        $this->assertSame(32, DB::table('audit_logs')->where('action', 'appointment_event.created')->count());
        $this->assertSame(0, DB::table('appointment_events')->whereNotNull('note')->count());
    }

    public function test_seeder_rolls_back_events_with_a_failed_audit(): void
    {
        $this->demoClinics();
        DB::unprepared("CREATE TRIGGER fail_event_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'appointment_event.created' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            app()->call([app(DemoAppointmentSeeder::class), 'run']);
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertSame(0, DB::table('appointment_events')->count());
            $this->assertSame(0, DB::table('appointments')->count());
        }
    }
}
