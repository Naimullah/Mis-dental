<?php

namespace Tests\Feature;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Models\Appointments\Appointment;
use App\Models\Audit\AuditLog;
use App\Models\Users\User;
use App\Services\Appointments\AppointmentNumberAllocator;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Appointments\DemoAppointmentSeeder;
use Database\Seeders\ClinicRooms\DemoClinicRoomSeeder;
use Database\Seeders\DentistSchedules\DemoDentistScheduleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AppointmentSchemaTest extends TestCase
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

    public function test_replay_indexes_enums_factory_and_populated_rollback_refusal(): void
    {
        $migration = require database_path('migrations/appointments/2026_12_17_100000_create_appointments_table.php');
        $migration->down();
        $migration->up();
        foreach ([['clinic_id', 'appointment_no'], ['clinic_id', 'id'], ['clinic_id', 'branch_id', 'id']] as $columns) {
            $this->assertTrue(Schema::hasIndex('appointments', $columns, 'unique'));
        }
        foreach ([['clinic_id', 'branch_id', 'starts_at'], ['dentist_id', 'starts_at'], ['room_id', 'starts_at'], ['clinic_id', 'patient_id'], ['clinic_id', 'clinic_service_id'], ['status', 'pending_expires_at']] as $columns) {
            $this->assertTrue(Schema::hasIndex('appointments', $columns), implode(',', $columns));
        }
        $this->assertSame(['pending', 'confirmed', 'arrived', 'in_treatment', 'completed', 'cancelled', 'no_show', 'expired'], AppointmentStatus::values());
        $this->assertSame(['staff', 'walk_in', 'online'], AppointmentSource::values());

        $f = $this->fixture(61);
        $appointment = Appointment::factory()->forBranch(61, $f['branch'])->state(['patient_id' => $f['patient'], 'dentist_id' => $f['dentist'],
            'clinic_service_id' => $f['service'], 'created_by' => $f['user']])->create();
        $fresh = $appointment->fresh();
        $this->assertSame(AppointmentStatus::Confirmed, $fresh->status);
        $this->assertSame('2026-12-19 03:30:00', $fresh->starts_at->format('Y-m-d H:i:s'));
        $this->assertArrayNotHasKey('reason', $fresh->toArray());

        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    public function test_keys_are_restrictive_and_tenant_safe(): void
    {
        $a = $this->fixture(61, false, 'BRA');
        $b = $this->fixture(62, false, 'BRB');
        $sibling = DB::table('clinic_branches')->insertGetId(['clinic_id' => 61, 'code' => 'SIB', 'name' => 'Sibling', 'status' => 'draft']);
        $siblingRoom = DB::table('clinic_rooms')->insertGetId(['clinic_id' => 61, 'branch_id' => $sibling, 'code' => 'ROOM-02', 'name' => 'Room', 'room_type' => 'TREATMENT']);

        $this->insert($a, ['room_id' => $a['room']]);
        foreach ([
            ['patient_id' => $b['patient']], ['dentist_id' => $b['dentist']], ['clinic_service_id' => $b['service']],
            ['room_id' => $b['room']], ['room_id' => $siblingRoom], ['branch_id' => $b['branch']], ['clinic_id' => 999], ['created_by' => 99999],
        ] as $override) {
            $this->reject(fn () => $this->insert($a, $override + ['starts_at' => '2026-12-20 04:00:00', 'ends_at' => '2026-12-20 04:30:00']));
        }
        $this->reject(fn () => DB::table('patients')->where('id', $a['patient'])->delete());
        $this->reject(fn () => DB::table('dentists')->where('id', $a['dentist'])->delete());
        $this->reject(fn () => DB::table('clinic_services')->where('id', $a['service'])->delete());
        $this->reject(fn () => DB::table('clinic_rooms')->where('id', $a['room'])->delete());
    }

    public function test_field_bounds_and_number_uniqueness_within_the_clinic(): void
    {
        $a = $this->fixture(61, false, 'BRA');
        $b = $this->fixture(62, false, 'BRB');
        $day = ['starts_at' => '2026-12-21 04:00:00', 'ends_at' => '2026-12-21 04:30:00'];
        foreach ([
            ['appointment_no' => 'AP-1'], ['appointment_no' => 'AP-12345A'], ['appointment_no' => 'PT-000001'], ['appointment_no' => 'ap-000001'],
            ['starts_at' => '2026-12-21 04:30:00'], ['starts_at' => '2026-12-21 05:00:00'], ['starts_at' => '2026-12-21'], ['ends_at' => '2026-12-21T04:30:00'],
            ['ends_at' => '2026-12-22 04:00:01'], ['status' => 'paused'], ['status' => 'Confirmed'], ['source' => 'phone'], ['source' => null],
            ['status' => 'pending', 'pending_expires_at' => null], ['status' => 'pending', 'pending_expires_at' => '2026-12-21 04:00:01'],
            ['pending_expires_at' => '2026-12-20 04:00:00'], ['reason' => str_repeat('a', 2001)], ['reason' => "a\0b"],
            ['deleted_at' => '2026-12-21 00:00:00'], ['status' => 'cancelled', 'deleted_at' => '2026-12-21 00:00:00'],
        ] as $override) {
            $this->reject(fn () => $this->insert($a, $override + $day));
        }
        $this->insert($a, ['appointment_no' => 'AP-000900', 'status' => 'pending', 'pending_expires_at' => '2026-12-21 04:00:00', 'reason' => str_repeat('a', 2000)] + $day);
        $this->insert($a, ['appointment_no' => 'AP-000901', 'starts_at' => '2026-12-22 04:00:00', 'ends_at' => '2026-12-23 04:00:00']);
        $this->reject(fn () => $this->insert($a, ['appointment_no' => 'AP-000900', 'starts_at' => '2026-12-24 04:00:00', 'ends_at' => '2026-12-24 04:30:00']));
        $this->insert($b, ['appointment_no' => 'AP-000900']);
        $this->assertSame(3, DB::table('appointments')->count());
    }

    public function test_lawful_first_states_and_allowed_moves_only(): void
    {
        $f = $this->fixture(61);
        foreach ([
            ['status' => 'arrived'], ['status' => 'completed'], ['status' => 'cancelled'], ['status' => 'confirmed', 'source' => 'walk_in'],
            ['status' => 'pending', 'source' => 'walk_in', 'pending_expires_at' => '2026-12-19 04:00:00'],
        ] as $i => $override) {
            $this->reject(fn () => $this->insert($f, $override + ['starts_at' => sprintf('2026-12-%02d 04:00:00', 10 + $i), 'ends_at' => sprintf('2026-12-%02d 04:30:00', 10 + $i)]));
        }

        $allowed = ['pending' => ['confirmed', 'cancelled', 'expired'], 'confirmed' => ['arrived', 'cancelled', 'no_show'],
            'arrived' => ['in_treatment', 'cancelled'], 'in_treatment' => ['completed']];
        $slot = 0;
        foreach (AppointmentStatus::cases() as $from) {
            foreach (AppointmentStatus::cases() as $to) {
                if ($from === $to) {
                    continue;
                }
                $day = sprintf('2026-12-%02d', 1 + ++$slot % 28);
                $id = $this->start($f, $from, ['starts_at' => "$day 04:00:00", 'ends_at' => "$day 04:30:00", 'dentist_id' => $this->extraDentist($f, $slot)]);
                $lawful = in_array($to->value, $allowed[$from->value] ?? [], true);
                $update = fn () => DB::table('appointments')->where('id', $id)->update(['status' => $to->value, 'pending_expires_at' => null]);
                $lawful ? $update() : $this->reject($update);
                $this->assertSame($lawful, $from->canBecome($to));
            }
        }
        $this->assertSame([], AppointmentStatus::Completed->moves());
        $this->assertTrue(AppointmentStatus::Expired->isFinal());
        $this->assertFalse(AppointmentStatus::Cancelled->blocks());
        $this->assertTrue(AppointmentStatus::Completed->blocks());
    }

    /** Creates an appointment in $status by a lawful path. */
    private function start(array $f, AppointmentStatus $status, array $override = []): int
    {
        $paths = ['pending' => ['pending'], 'confirmed' => ['confirmed'], 'arrived' => ['confirmed', 'arrived'], 'in_treatment' => ['confirmed', 'arrived', 'in_treatment'],
            'completed' => ['confirmed', 'arrived', 'in_treatment', 'completed'], 'cancelled' => ['confirmed', 'cancelled'], 'no_show' => ['confirmed', 'no_show'],
            'expired' => ['pending', 'expired']];
        $path = $paths[$status->value];
        $first = $path[0];
        $id = $this->insert($f, $override + ['status' => $first, 'pending_expires_at' => $first === 'pending' ? '2026-11-01 00:00:00' : null]);
        foreach (array_slice($path, 1) as $next) {
            DB::table('appointments')->where('id', $id)->update(['status' => $next, 'pending_expires_at' => null]);
        }

        return $id;
    }

    private function extraDentist(array $f, int $slot): int
    {
        $key = $f['clinic'].'-'.$slot;
        if (! isset($this->made[$key])) {
            $employee = DB::table('employees')->insertGetId(['clinic_id' => $f['clinic'], 'employee_no' => 'X-'.$slot, 'department_id' => DB::table('departments')->where('clinic_id', $f['clinic'])->value('id'),
                'position_id' => DB::table('positions')->where('clinic_id', $f['clinic'])->value('id'), 'first_name' => 'X', 'last_name' => 'Y'.$slot, 'hire_date' => '2026-01-01',
                'employment_type' => 'permanent', 'status' => 'active']);
            $this->made[$key] = DB::table('dentists')->insertGetId(['clinic_id' => $f['clinic'], 'employee_id' => $employee, 'professional_registration_no' => 'X-'.$slot.'-'.$f['clinic'],
                'license_country_code' => 'AF', 'license_type_id' => DB::table('dentists')->value('license_type_id'), 'professional_status' => 'active']);
        }

        return $this->made[$key];
    }

    public function test_final_states_and_arrived_appointments_are_frozen_and_identity_is_fixed(): void
    {
        $f = $this->fixture(61);
        $g = $this->fixture(62);
        $confirmed = $this->insert($f);
        $update = fn (int $id, array $values) => fn () => DB::table('appointments')->where('id', $id)->update($values);

        foreach ([['clinic_id' => 62], ['branch_id' => $g['branch']], ['patient_id' => $f['patient2']], ['appointment_no' => 'AP-999999'], ['source' => 'online'],
            ['created_by' => $g['user']], ['created_at' => '2000-01-01 00:00:00'], ['id' => 999]] as $values) {
            $this->reject($update($confirmed, $values));
        }
        $this->reject(fn () => DB::table('appointments')->where('id', $confirmed)->delete());
        $this->reject(fn () => Appointment::query()->whereKey($confirmed)->forceDelete());
        $update($confirmed, ['starts_at' => '2026-12-19 05:00:00', 'ends_at' => '2026-12-19 05:30:00', 'reason' => 'note', 'room_id' => $f['room'], 'clinic_service_id' => $f['service']])();

        $arrived = $this->start($f, AppointmentStatus::Arrived, ['starts_at' => '2026-12-20 04:00:00', 'ends_at' => '2026-12-20 04:30:00']);
        $this->reject($update($arrived, ['starts_at' => '2026-12-20 04:30:00', 'ends_at' => '2026-12-20 05:00:00']));
        $this->reject($update($arrived, ['dentist_id' => $this->extraDentist($f, 900)]));
        $this->reject($update($arrived, ['clinic_service_id' => $f['service'] + 99]));
        $update($arrived, ['room_id' => $f['room'], 'reason' => 'changed'])();
        $update($arrived, ['status' => 'in_treatment'])();

        $done = $this->start($f, AppointmentStatus::Completed, ['starts_at' => '2026-12-21 04:00:00', 'ends_at' => '2026-12-21 04:30:00']);
        foreach ([['reason' => 'x'], ['room_id' => $f['room']], ['starts_at' => '2026-12-21 05:00:00', 'ends_at' => '2026-12-21 05:30:00']] as $values) {
            $this->reject($update($done, $values));
        }
        $update($done, ['updated_at' => '2026-12-22 00:00:00'])();
    }

    public function test_overlaps_are_refused_for_dentist_and_room_but_not_touching_or_freed_time(): void
    {
        $f = $this->fixture(61);
        $other = $this->extraDentist($f, 1);
        $second = DB::table('clinic_rooms')->insertGetId(['clinic_id' => 61, 'branch_id' => $f['branch'], 'code' => 'ROOM-02', 'name' => 'Room', 'room_type' => 'TREATMENT']);
        $at = fn (string $from, string $to, array $o = []) => ['starts_at' => "2026-12-19 $from", 'ends_at' => "2026-12-19 $to"] + $o;

        $first = $this->insert($f, $at('04:00:00', '05:00:00', ['room_id' => $f['room']]));
        $this->reject(fn () => $this->insert($f, $at('04:30:00', '05:30:00', ['room_id' => $second])));
        $this->reject(fn () => $this->insert($f, $at('03:30:00', '04:30:00', ['status' => 'pending', 'pending_expires_at' => '2026-12-01 00:00:00'])));
        $this->reject(fn () => $this->insert($f, $at('04:00:00', '05:00:00', ['dentist_id' => $other, 'room_id' => $f['room']])));
        $this->reject(fn () => $this->insert($f, $at('04:15:00', '04:45:00', ['dentist_id' => $other, 'room_id' => $f['room']])));
        $this->insert($f, $at('04:15:00', '04:45:00', ['dentist_id' => $other, 'room_id' => $second]));
        $this->insert($f, $at('05:00:00', '06:00:00', ['room_id' => $f['room'], 'patient_id' => $f['patient2']]));
        $this->insert($f, $at('05:00:00', '06:00:00', ['dentist_id' => $other, 'room_id' => $second, 'patient_id' => $f['patient3']]));

        DB::table('appointments')->where('id', $first)->update(['status' => 'cancelled']);
        $this->insert($f, $at('04:00:00', '05:00:00', ['room_id' => $f['room']]));
        $this->assertSame(5, DB::table('appointments')->count());
    }

    public function test_only_final_unreferenced_states_can_be_archived_and_restore_keeps_the_state(): void
    {
        $f = $this->fixture(61);
        $day = fn (int $n) => ['starts_at' => sprintf('2026-12-%02d 04:00:00', $n), 'ends_at' => sprintf('2026-12-%02d 04:30:00', $n)];
        $archive = fn (int $id) => fn () => DB::table('appointments')->where('id', $id)->update(['deleted_at' => now()]);
        foreach (['pending', 'confirmed', 'arrived', 'in_treatment', 'completed'] as $n => $state) {
            $this->reject($archive($this->start($f, AppointmentStatus::from($state), $day(2 + $n))));
        }
        foreach (['cancelled', 'no_show', 'expired'] as $n => $state) {
            $id = $this->start($f, AppointmentStatus::from($state), $day(10 + $n));
            $archive($id)();
            $this->assertNotNull(DB::table('appointments')->where('id', $id)->value('deleted_at'));
            DB::table('appointments')->where('id', $id)->update(['deleted_at' => null]);
            $this->assertSame($state, DB::table('appointments')->where('id', $id)->value('status'));
            $archive($id)();
            $this->reject(fn () => DB::table('appointments')->where('id', $id)->update(['reason' => 'x']));
        }
        $this->assertSame(3, Appointment::onlyTrashed()->count());
        $this->assertSame(5, Appointment::count());
    }

    public function test_numbers_are_allocated_per_clinic_in_a_transaction_and_the_counter_only_advances(): void
    {
        $this->ensureClinic(61);
        $this->ensureClinic(62);
        $allocator = app(AppointmentNumberAllocator::class);
        DB::transaction(function () use ($allocator): void {
            $this->assertSame('AP-000001', $allocator->allocate(61));
            $this->assertSame('AP-000002', $allocator->allocate(61));
            $this->assertSame('AP-000001', $allocator->allocate(62));
        });
        $this->reject(fn () => DB::table('appointment_number_sequences')->where('clinic_id', 61)->update(['last_value' => 9]));
        $this->reject(fn () => DB::table('appointment_number_sequences')->insert(['clinic_id' => 61, 'last_value' => 1]));
        $this->reject(fn () => DB::table('appointment_number_sequences')->where('clinic_id', 61)->delete());
        $this->reject(fn () => DB::table('appointment_number_sequences')->insert(['clinic_id' => 999, 'last_value' => 1]));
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
        app()->call([app(DemoAppointmentSeeder::class), 'run']);
    }

    public function test_demo_seeder_is_idempotent_audited_without_text_and_skips_missing_data(): void
    {
        $this->callSeeder();
        $this->assertSame(0, DB::table('appointments')->count());

        $this->demoClinics();
        $other = $this->fixture(43, true, 'OTH');
        $this->callSeeder();
        $this->callSeeder();

        $this->assertSame(16, DB::table('appointments')->count());
        $this->assertSame(0, DB::table('appointments')->where('clinic_id', 43)->count());
        $this->assertSame(['arrived', 'cancelled', 'completed', 'confirmed', 'expired', 'in_treatment', 'no_show', 'pending'], DB::table('appointments')->where('clinic_id', 41)->orderBy('status')->pluck('status')->all());
        $this->assertSame(['AP-000001', 'AP-000002', 'AP-000003', 'AP-000004', 'AP-000005', 'AP-000006', 'AP-000007', 'AP-000008'], DB::table('appointments')->where('clinic_id', 41)->orderBy('id')->pluck('appointment_no')->all());
        $this->assertSame(3, DB::table('clinic_services')->where('clinic_id', 41)->count());
        $this->assertSame(1, DB::table('appointments')->where('source', 'walk_in')->where('clinic_id', 41)->count());
        $this->assertSame(0, DB::table('appointments')->whereNotNull('pending_expires_at')->where('status', '<>', 'pending')->count());
        $this->assertSame(8, DB::table('appointments')->where('clinic_id', 41)->whereNotNull('room_id')->count());
        $this->assertSame('2026-12-19 03:30:00', DB::table('appointments')->where(['clinic_id' => 41, 'status' => 'completed'])->value('starts_at'));
        $this->assertSame(8, DB::table('appointment_number_sequences')->where('clinic_id', 41)->value('last_value'));

        Appointment::query()->where('clinic_id', 41)->where('status', 'cancelled')->delete();
        $this->callSeeder();
        $this->assertSame(16, Appointment::withTrashed()->count());

        $logs = AuditLog::where('entity_type', 'appointment')->get();
        $this->assertCount(16, $logs);
        foreach ($logs as $log) {
            $this->assertSame('appointment.created', $log->action);
            $this->assertSame('console', $log->source);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->assertStringNotContainsString('Demo', json_encode(DB::table('audit_logs')->get()).json_encode(DB::table('audit_log_changes')->get()));
        $this->assertSame($other['clinic'], 43);
    }

    public function test_seeder_rolls_back_on_failed_audit_and_refuses_production(): void
    {
        $this->demoClinics();
        DB::unprepared("CREATE TRIGGER fail_appointment_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'appointment.created' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->callSeeder();
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertSame(0, DB::table('appointments')->count());
            $this->assertSame(0, DB::table('appointment_number_sequences')->count());
        }
        DB::unprepared('DROP TRIGGER fail_appointment_audit');

        $this->app['env'] = 'production';
        $this->expectException(\RuntimeException::class);
        $this->callSeeder();
    }
}
