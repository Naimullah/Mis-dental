<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\ClinicRooms\ClinicRoom;
use App\Services\Audit\AuditTrail;
use Database\Seeders\ClinicRooms\DemoClinicRoomSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ClinicRoomSchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    private function branch(int $clinic, string $code = 'MAIN', string $status = 'draft'): int
    {
        $this->ensureClinic($clinic);

        return DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => $code, 'name' => 'Test', 'status' => $status]);
    }

    /** @return array<string, mixed> */
    private function row(int $clinic, int $branch, array $override = []): array
    {
        return $override + ['clinic_id' => $clinic, 'branch_id' => $branch, 'code' => 'ROOM-1', 'name' => 'Synthetic room', 'room_type' => 'TREATMENT'];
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
        $migration = require database_path('migrations/rooms/2026_12_16_080000_create_clinic_rooms_table.php');
        $migration->down();
        $migration->up();
        $this->assertTrue(Schema::hasIndex('clinic_rooms', ['clinic_id', 'code'], 'unique'));
        $this->assertTrue(Schema::hasIndex('clinic_rooms', ['clinic_id', 'id'], 'unique'));
        $this->assertTrue(Schema::hasIndex('clinic_rooms', ['clinic_id', 'branch_id', 'id'], 'unique'));
        $this->assertTrue(Schema::hasIndex('clinic_rooms', ['clinic_id', 'branch_id', 'is_active']));

        $branch = $this->branch(41);
        $room = ClinicRoom::factory()->forBranch(41, $branch)->create();
        $this->assertTrue($room->refresh()->is_active);
        $this->assertSame($branch, (int) $room->branch->id);
        $this->assertSame(41, (int) $room->clinic->id);
        $this->assertSame(1, ClinicRoom::forBranch(41, $branch)->count());
        $this->assertSame(0, ClinicRoom::forBranch(41, $branch + 1)->count());
        $room->update(['is_active' => false]);
        $room->delete();
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    public function test_branch_and_clinic_references_are_restrictive_and_tenant_safe(): void
    {
        $a = $this->branch(41);
        $b = $this->branch(42);
        $table = DB::table('clinic_rooms');
        $this->reject(fn () => $table->insert($this->row(41, $b)));
        $this->reject(fn () => $table->insert($this->row(42, $a)));
        $this->reject(fn () => $table->insert($this->row(41, 9999)));
        $this->reject(fn () => $table->insert($this->row(9999, $a)));
        $this->reject(fn () => $table->insert($this->row(41, $a, ['branch_id' => null])));
        $this->reject(fn () => $table->insert($this->row(41, $a, ['clinic_id' => null])));
        $table->insert($this->row(41, $a));

        $this->reject(fn () => DB::table('clinic_branches')->where('id', $a)->delete());
        $this->reject(fn () => DB::table('clinics')->where('id', 41)->delete());
        $this->assertSame(1, DB::table('clinic_rooms')->count());
    }

    public function test_field_bounds_and_code_uniqueness_within_the_clinic(): void
    {
        $a = $this->branch(41);
        $a2 = $this->branch(41, 'SECOND');
        $b = $this->branch(42);
        $table = DB::table('clinic_rooms');
        foreach ([null, '', ' ', 'room-1', 'ROOM 1', "R\0", '-R', '_R', str_repeat('R', 41)] as $bad) {
            $this->reject(fn () => $table->insert($this->row(41, $a, ['code' => $bad])));
        }
        foreach ([null, '', '   ', "A\0B", "A\nB", "A\tB", str_repeat('n', 181)] as $bad) {
            $this->reject(fn () => $table->insert($this->row(41, $a, ['code' => 'OK', 'name' => $bad])));
        }
        foreach ([null, '', 'treatment', 'BAD TYPE', "T\0", str_repeat('T', 41)] as $bad) {
            $this->reject(fn () => $table->insert($this->row(41, $a, ['code' => 'OK', 'room_type' => $bad])));
        }
        foreach ([null, 2, -1] as $bad) {
            $this->reject(fn () => $table->insert($this->row(41, $a, ['code' => 'OK', 'is_active' => $bad])));
        }
        $this->assertSame(0, $table->count());

        $table->insert($this->row(41, $a, ['code' => 'A-1_B']));
        $this->reject(fn () => $table->insert($this->row(41, $a, ['code' => 'A-1_B'])));
        $this->reject(fn () => $table->insert($this->row(41, $a2, ['code' => 'A-1_B'])));
        $table->insert($this->row(42, $b, ['code' => 'A-1_B']));
        $this->assertSame(2, $table->count());
        $this->assertSame(1, (int) DB::table('clinic_rooms')->where('clinic_id', 41)->value('is_active'));
        $table->insert($this->row(41, $a, ['code' => 'NAME-MAX', 'name' => str_repeat('ن', 180)]));
    }

    public function test_identity_is_fixed_rows_are_never_deleted_or_replaced_and_editable_fields_change(): void
    {
        $a = $this->branch(41);
        $a2 = $this->branch(41, 'SECOND');
        $b = $this->branch(42);
        $id = DB::table('clinic_rooms')->insertGetId($this->row(41, $a));
        $row = fn () => DB::table('clinic_rooms')->where('id', $id);

        foreach ([['id' => $id + 10], ['clinic_id' => 42], ['branch_id' => $a2], ['branch_id' => $b], ['code' => 'OTHER'], ['created_at' => '2020-01-01 00:00:00']] as $change) {
            $this->reject(fn () => $row()->update($change));
        }
        $this->reject(fn () => $row()->delete());
        $this->reject(fn () => DB::table('clinic_rooms')->insert($this->row(41, $a, ['id' => $id, 'code' => 'ROOM-2'])));
        $this->reject(fn () => DB::statement("INSERT OR REPLACE INTO clinic_rooms (clinic_id, branch_id, code, name, room_type) VALUES (41, $a, 'ROOM-1', 'Replaced', 'OTHER')"));
        $this->assertSame('Synthetic room', $row()->value('name'));

        $row()->update(['name' => 'Renamed room', 'room_type' => 'SURGERY', 'is_active' => 0, 'updated_at' => now()]);
        $this->assertSame(['Renamed room', 'SURGERY', 0], [$row()->value('name'), $row()->value('room_type'), (int) $row()->value('is_active')]);
        $this->assertSame(1, DB::table('clinic_rooms')->count());
    }

    public function test_archived_rooms_are_inactive_keep_their_code_and_restore_only_inactive(): void
    {
        $a = $this->branch(41);
        $id = DB::table('clinic_rooms')->insertGetId($this->row(41, $a));
        $row = fn () => DB::table('clinic_rooms')->where('id', $id);

        $this->reject(fn () => $row()->update(['deleted_at' => now()]));
        $row()->update(['is_active' => 0]);
        $row()->update(['deleted_at' => now()]);
        $this->reject(fn () => $row()->update(['is_active' => 1]));
        $this->reject(fn () => DB::table('clinic_rooms')->insert($this->row(41, $a)));
        $this->reject(fn () => $row()->update(['deleted_at' => null, 'is_active' => 1]));
        $row()->update(['deleted_at' => null]);
        $this->assertNull($row()->value('deleted_at'));
        $this->assertSame(0, (int) $row()->value('is_active'));
    }

    public function test_demo_seeder_is_idempotent_audited_without_text_and_skips_missing_data(): void
    {
        $this->callSeeder();
        $this->assertSame(0, DB::table('clinic_rooms')->count());

        foreach ([['DEMO-KABUL', 41], ['DEMO-HERAT', 42]] as [$code, $id]) {
            $this->ensureClinic($id);
            DB::table('clinics')->where('id', $id)->update(['code' => $code]);
            DB::table('clinic_branches')->insert(['clinic_id' => $id, 'code' => 'MAIN', 'name' => 'Main', 'is_main_branch' => 1, 'status' => 'draft']);
        }
        DB::table('clinic_branches')->insert(['clinic_id' => 41, 'code' => 'SECOND', 'name' => 'Second', 'status' => 'draft']);
        $this->ensureClinic(43);
        DB::table('clinic_branches')->insert(['clinic_id' => 43, 'code' => 'MAIN', 'name' => 'Other', 'is_main_branch' => 1, 'status' => 'draft']);

        $this->callSeeder();
        $this->callSeeder();
        $this->assertSame(8, DB::table('clinic_rooms')->count());
        $this->assertSame(0, DB::table('clinic_rooms')->where('clinic_id', 43)->count());
        $this->assertSame(0, DB::table('clinic_rooms')->whereNotIn('branch_id', DB::table('clinic_branches')->where('is_main_branch', 1)->pluck('id'))->count());
        $this->assertSame(2, DB::table('clinic_rooms')->where('is_active', 0)->count());
        $this->assertSame(['ROOM-01', 'ROOM-02', 'ROOM-03', 'ROOM-04'], DB::table('clinic_rooms')->where('clinic_id', 41)->orderBy('code')->pluck('code')->all());

        ClinicRoom::query()->where('clinic_id', 41)->where('code', 'ROOM-04')->update(['is_active' => false]);
        ClinicRoom::query()->where('clinic_id', 41)->where('code', 'ROOM-04')->delete();
        $this->callSeeder();
        $this->assertSame(8, ClinicRoom::withTrashed()->count());
        $this->assertSame(1, ClinicRoom::withTrashed()->where('clinic_id', 41)->where('code', 'ROOM-04')->count());

        $logs = AuditLog::where('entity_type', 'clinic_room')->get();
        $this->assertCount(8, $logs);
        foreach ($logs as $log) {
            $this->assertSame('clinic_room.created', $log->action);
            $this->assertSame('console', $log->source);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $dump = json_encode(DB::table('audit_logs')->get()).json_encode(DB::table('audit_log_changes')->get());
        $this->assertStringNotContainsString('Demo ', $dump);
    }

    public function test_seeder_rolls_back_on_failed_audit_and_refuses_production(): void
    {
        $this->ensureClinic(41);
        DB::table('clinics')->where('id', 41)->update(['code' => 'DEMO-KABUL']);
        DB::table('clinic_branches')->insert(['clinic_id' => 41, 'code' => 'MAIN', 'name' => 'Main', 'is_main_branch' => 1, 'status' => 'draft']);

        DB::unprepared("CREATE TRIGGER fail_room_audit BEFORE INSERT ON audit_logs
            WHEN NEW.action = 'clinic_room.created' BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->callSeeder();
            $this->fail('Expected audit failure.');
        } catch (\Throwable) {
            $this->assertSame(0, DB::table('clinic_rooms')->count());
        }
        DB::unprepared('DROP TRIGGER fail_room_audit');

        $this->app['env'] = 'production';
        $this->expectException(\RuntimeException::class);
        $this->callSeeder();
    }

    private function callSeeder(): void
    {
        app()->call([app(DemoClinicRoomSeeder::class), 'run']);
    }
}
