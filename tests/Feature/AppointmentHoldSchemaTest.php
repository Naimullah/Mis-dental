<?php

namespace Tests\Feature;

use App\Enums\AppointmentHoldStatus;
use App\Models\Appointments\Appointment;
use App\Models\Appointments\AppointmentHold;
use App\Models\Audit\AuditLog;
use App\Models\Roles\Role;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Roles\RoleCatalog;
use Database\Seeders\Appointments\DemoAppointmentHoldSeeder;
use Database\Seeders\ClinicRooms\DemoClinicRoomSeeder;
use Database\Seeders\DentistSchedules\DemoDentistScheduleSeeder;
use Database\Seeders\Patients\DemoPatientSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDOException;
use RuntimeException;
use Tests\TestCase;

class AppointmentHoldSchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame(1, DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
    }

    private function seedParents(): void
    {
        app(RoleCatalog::class)->sync(true);
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);
        User::factory()->create()->roles()->attach(Role::where('code', 'platform_admin')->sole(), [
            'assigned_by' => $owner->id, 'assigned_at' => now(),
        ]);
        $this->seed([DemoPatientSeeder::class, DemoClinicRoomSeeder::class, DemoDentistScheduleSeeder::class]);
    }

    /** @return array<string, int> */
    private function parties(string $code = 'DEMO-KABUL'): array
    {
        $clinic = DB::table('clinics')->where('code', $code)->value('id');

        return [
            'clinic_id' => $clinic,
            'branch_id' => DB::table('clinic_branches')->where('clinic_id', $clinic)->value('id'),
            'dentist_id' => DB::table('dentists')->where('clinic_id', $clinic)->value('id'),
            'patient_id' => DB::table('patients')->where('clinic_id', $clinic)->value('id'),
            'room_id' => DB::table('clinic_rooms')->where('clinic_id', $clinic)->value('id'),
        ];
    }

    private function reject(callable $write, ?string $reason = null): void
    {
        try {
            $write();
            $this->fail('Expected a database constraint to reject this write.');
        } catch (PDOException $error) {
            $this->assertSame('23000', (string) $error->getCode());
            if ($reason !== null) {
                $this->assertStringContainsString($reason, $error->getMessage());
            }
        }
    }

    public function test_migration_replay_factory_scope_and_retention(): void
    {
        $migration = require database_path('migrations/appointments/2026_12_31_180000_create_appointment_holds_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('appointment_holds'));
        $this->assertSame(0, DB::table('sqlite_master')->where('name', 'like', 'appointments_check_holds_%')->count());
        $migration->up();
        $this->assertCount(12, Schema::getColumnListing('appointment_holds'));
        foreach ([['clinic_id', 'branch_id', 'dentist_id', 'patient_id', 'room_id'], ['clinic_id', 'dentist_id', 'starts_at'],
            ['clinic_id', 'room_id', 'starts_at'], ['clinic_id', 'branch_id', 'status', 'expires_at']] as $columns) {
            $this->assertTrue(Schema::hasIndex('appointment_holds', $columns));
        }
        $this->assertTrue(Schema::hasIndex('appointment_holds', ['hold_token_hash'], 'unique'));
        $this->seedParents();
        $p = $this->parties();
        $hold = AppointmentHold::factory()->forBranch($p['clinic_id'], $p['branch_id'])->create([
            'dentist_id' => $p['dentist_id'], 'patient_id' => $p['patient_id'],
        ])->fresh();
        $this->assertNull($hold->room_id);
        $this->assertSame(AppointmentHoldStatus::Held, $hold->status);
        $this->assertTrue($hold->starts_at->lt($hold->ends_at));
        $this->assertTrue($hold->expires_at->lte($hold->starts_at));
        $this->assertTrue($hold->isGuarded('hold_token_hash'));
        $this->assertTrue($hold->isGuarded('status'));
        $this->assertFalse(AppointmentHold::forBranch($p['clinic_id'], -1)->exists());
        $this->assertFalse(AppointmentHold::forBranch(-1, $p['branch_id'])->exists());
        $this->assertSame($hold->id, AppointmentHold::forBranch($p['clinic_id'], $p['branch_id'])->sole()->id);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot drop retained appointment holds.');
        $migration->down();
    }

    public function test_tenant_branch_dates_hash_and_initial_state_are_enforced_by_sqlite(): void
    {
        $this->seedParents();
        $a = $this->parties();
        $b = $this->parties('DEMO-HERAT');
        foreach ($b as $key => $value) {
            $this->reject(fn () => AppointmentHold::factory()->create([$key => $value] + $a), 'FOREIGN KEY');
        }
        $other = DB::table('clinic_branches')->insertGetId(['clinic_id' => $a['clinic_id'], 'code' => 'OTHER', 'name' => 'Other', 'status' => 'draft']);
        $this->reject(fn () => AppointmentHold::factory()->create(['branch_id' => $other] + $a), 'FOREIGN KEY');
        foreach ([
            ['status' => 'other'], ['status' => 'released'], ['status' => 'expired'], ['status' => 'converted'],
            ['deleted_at' => now()], ['starts_at' => 'bad'], ['ends_at' => '2099-02-30 11:00:00'],
            ['ends_at' => now()], ['expires_at' => now()->subMinute()], ['expires_at' => now()->addDays(3)],
            ['hold_token_hash' => null], ['hold_token_hash' => str_repeat('a', 63)], ['hold_token_hash' => str_repeat('G', 64)],
        ] as $invalid) {
            $this->reject(fn () => DB::table('appointment_holds')->insert($invalid + $a + AppointmentHold::factory()->raw()));
        }
        $this->assertDatabaseCount('appointment_holds', 0);
    }

    public function test_state_graph_archive_restore_and_replacement_protection(): void
    {
        $this->seedParents();
        $p = $this->parties();
        $this->assertSame(['held', 'converted', 'released', 'expired'], AppointmentHoldStatus::values());
        foreach (AppointmentHoldStatus::cases() as $from) {
            foreach (AppointmentHoldStatus::cases() as $to) {
                $this->assertSame($from->value === 'held' && $to->value !== 'held', $from->canBecome($to));
            }
        }
        $hold = AppointmentHold::factory()->create($p);
        $row = DB::table('appointment_holds')->where('id', $hold->id);
        foreach (['status' => 'expired', 'room_id' => null, 'expires_at' => now(), 'deleted_at' => now(),
            'hold_token_hash' => str_repeat('a', 64), 'ends_at' => now()->addDays(2)] as $key => $value) {
            $this->reject(fn () => $row->update([$key => $value]));
        }
        $hold->status = AppointmentHoldStatus::Released;
        $hold->save();
        $this->assertTrue($hold->delete());
        $this->assertFalse(AppointmentHold::query()->exists());
        $this->assertTrue($hold->restore());
        $this->assertSame(AppointmentHoldStatus::Released, $hold->fresh()->status);
        $this->reject(fn () => $row->update(['status' => 'held']));
        $this->reject(fn () => $row->delete());
        $this->reject(fn () => DB::statement('INSERT OR REPLACE INTO appointment_holds SELECT id, clinic_id, branch_id,
            dentist_id, patient_id, room_id, starts_at, ends_at, expires_at, hold_token_hash, ?, NULL FROM appointment_holds', ['held']), 'cannot be replaced');
        $this->reject(fn () => AppointmentHold::factory()->create(['hold_token_hash' => $hold->hold_token_hash] + $p), 'cannot be replaced');

        $next = AppointmentHold::factory()->create($p);
        $next->status = AppointmentHoldStatus::Converted;
        $next->save();
        $this->reject(fn () => $next->delete());
        $this->reject(fn () => DB::table('appointment_holds')->where('id', $next->id)->update(['status' => 'released']));
    }

    public function test_reservations_exclude_overlapping_appointments_and_holds_in_both_directions(): void
    {
        $this->seedParents();
        $p = $this->parties();
        $hold = AppointmentHold::factory()->create($p);
        $slot = ['starts_at' => $hold->starts_at, 'ends_at' => $hold->ends_at];
        $booking = $p + [
            'clinic_service_id' => DB::table('clinic_services')->insertGetId(['clinic_id' => $p['clinic_id'],
                'code' => 'HOLD-TEST', 'display_name' => 'Service', 'is_active' => 1]),
            'created_by' => User::factory()->create()->id,
        ];
        $this->reject(fn () => AppointmentHold::factory()->create(['room_id' => null] + $slot + $p), 'slot is unavailable');
        $this->reject(fn () => Appointment::factory()->create($booking + $slot), 'slot is held');
        $after = ['starts_at' => $hold->ends_at, 'ends_at' => $hold->ends_at->copy()->addMinutes(30)];
        $appointment = Appointment::factory()->create($booking + $after);
        $this->reject(fn () => $appointment->update($slot), 'slot is held');
        $this->reject(fn () => AppointmentHold::factory()->create($after + $p), 'slot is unavailable');

        // A lapsed pending appointment cannot reclaim a slot reserved since it expired.
        $later = ['starts_at' => $hold->starts_at->copy()->addDay(), 'ends_at' => $hold->ends_at->copy()->addDay()];
        $pending = Appointment::factory()->pending(now()->subMinute()->toDateTimeString())->create($booking + $later);
        AppointmentHold::factory()->create($later + $p);
        $this->reject(fn () => DB::table('appointments')->where('id', $pending->id)
            ->update(['pending_expires_at' => now()->addMinute()]), 'slot is held');

        $dentist = (array) DB::table('dentists')->find($p['dentist_id']);
        unset($dentist['id']);
        $dentist['employee_id'] = DB::table('employees')->where('clinic_id', $p['clinic_id'])->where('id', '!=', $dentist['employee_id'])->value('id');
        $dentist['professional_registration_no'] = 'SECOND';
        $second = DB::table('dentists')->insertGetId($dentist);
        $this->reject(fn () => AppointmentHold::factory()->create(['dentist_id' => $second] + $slot + $p), 'slot is unavailable');
        AppointmentHold::factory()->create(['dentist_id' => $second, 'room_id' => null] + $slot + $p);
        $this->assertDatabaseCount('appointment_holds', 3);
    }

    public function test_two_writers_compete_for_a_lapsed_slot_before_cleanup(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'holds-177-');
        $this->assertIsString($file);
        $settings = ['driver' => 'sqlite', 'database' => $file, 'foreign_key_constraints' => true, 'busy_timeout' => 0];
        config(['database.connections.hold_writer' => $settings, 'database.connections.hold_rival' => $settings]);
        try {
            DB::usingConnection('hold_writer', function (): void {
                $this->artisan('migrate', ['--database' => 'hold_writer'])->assertSuccessful();
                $this->seedParents();
                $p = $this->parties();
                $first = AppointmentHold::factory()->create(['expires_at' => now()->addMinute()] + $p);
                $slot = ['starts_at' => $first->starts_at, 'ends_at' => $first->ends_at] + $p;
                $booking = $slot + [
                    'clinic_service_id' => DB::table('clinic_services')->insertGetId(['clinic_id' => $p['clinic_id'],
                        'code' => 'RACE', 'display_name' => 'Service', 'is_active' => 1]),
                    'created_by' => User::factory()->create()->id,
                ];
                // Advance only these two disposable SQLite clocks to the exact expiry boundary.
                $boundary = $first->expires_at->toDateTimeString();
                foreach (['hold_writer', 'hold_rival'] as $name) {
                    $pdo = DB::connection($name)->getPdo();
                    $pdo->sqliteCreateFunction('current_timestamp', fn () => $boundary, 0);
                }
                $reserve = fn () => AppointmentHold::factory()->connection('hold_rival')->create($slot);
                $book = fn () => Appointment::factory()->connection('hold_rival')->create($booking);
                DB::transaction(function () use ($slot, $reserve, $book): void {
                    AppointmentHold::factory()->create($slot);
                    foreach ([$reserve, $book] as $write) {
                        try {
                            $write();
                            $this->fail('A second writer acquired the occupied slot.');
                        } catch (PDOException $error) {
                            $this->assertSame(5, $error->errorInfo[1], 'Expected SQLITE_BUSY while the first writer holds its transaction.');
                        }
                    }
                });
                $this->reject($reserve, 'slot is unavailable');
                $this->reject($book, 'slot is held');
                $row = DB::table('appointment_holds')->where('id', $first->id);
                $this->reject(fn () => $row->update(['status' => 'converted']));
                $this->reject(fn () => $row->update(['status' => 'released']));
                $this->assertSame(1, $row->update(['status' => 'expired']));
                $this->assertSame(1, DB::table('appointment_holds')->where('status', 'held')->count());
                $this->assertSame(0, DB::table('appointments')->count());
            });
        } finally {
            DB::purge('hold_rival');
            DB::purge('hold_writer');
            unlink($file);
        }
    }

    public function test_demo_seeder_is_repeatable_audited_and_keeps_tokens_out_of_logs(): void
    {
        $this->seed(DemoAppointmentHoldSeeder::class);
        $this->assertDatabaseCount('appointment_holds', 0);
        $this->seedParents();
        DB::enableQueryLog();
        try {
            $this->seed(DemoAppointmentHoldSeeder::class);
            $this->seed(DemoAppointmentHoldSeeder::class);
            $queries = json_encode(DB::getQueryLog(), JSON_THROW_ON_ERROR);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $holds = AppointmentHold::all();
        $this->assertCount(2, $holds);
        $this->assertCount(2, $holds->pluck('clinic_id')->unique());
        $logs = AuditLog::where('entity_type', 'appointment_hold')->get();
        $this->assertCount(4, $logs);
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertSame('console', $log->source);
        }
        foreach ($holds as $hold) {
            $this->assertSame(AppointmentHoldStatus::Released, $hold->status);
            $this->assertArrayNotHasKey('hold_token_hash', $hold->toArray());
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $hold->hold_token_hash);
            $this->assertStringNotContainsString($hold->hold_token_hash, $queries.$logs->toJson().$hold->toJson());
        }
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_seeding_rolls_back_on_failed_audit_and_refuses_production(): void
    {
        $this->seedParents();
        DB::unprepared("CREATE TRIGGER fail_hold_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'appointment_hold.released' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        $this->reject(fn () => $this->seed(DemoAppointmentHoldSeeder::class), 'fixture audit failure');
        $this->assertDatabaseCount('appointment_holds', 0);
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'appointment_hold']);
        $this->app['env'] = 'production';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('local and testing');
        app()->call([app(DemoAppointmentHoldSeeder::class), 'run']);
    }
}
