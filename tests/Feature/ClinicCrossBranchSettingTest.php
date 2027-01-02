<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

final class ClinicCrossBranchSettingTest extends TestCase
{
    use RefreshDatabase;

    private const INPUT = [
        'online_booking_enabled' => false, 'patient_portal_enabled' => false,
        'appointment_buffer_minutes' => 0, 'default_dental_numbering_code' => 'fdi', 'default_paper_size' => 'A4',
        'cross_branch_patient_access_enabled' => true,
    ];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame('', DB::selectOne('PRAGMA database_list')->file);
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
    }

    public function test_sqlite_migration_rebuilds_and_rolls_back_without_losing_settings_or_guards(): void
    {
        $migration = require database_path('migrations/patients/2026_12_08_040000_allow_clinic_cross_branch_patient_access.php');
        $migration->down();
        $this->ensureClinic(60);
        $this->ensureClinic(61);
        DB::table('clinic_settings')->insert([
            'id' => 19, 'clinic_id' => 60, 'appointment_buffer_minutes' => 34, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sqlite_sequence')->where('name', 'clinic_settings')->update(['seq' => 50]);
        $original = DB::table('clinic_settings')->sole();
        $objects = $this->schemaObjects();
        $migration->up();
        $this->assertEquals($original, DB::table('clinic_settings')->sole());
        $this->assertSame($objects, $this->schemaObjects());
        $this->assertSame(50, (int) DB::table('sqlite_sequence')->where('name', 'clinic_settings')->value('seq'));
        $this->assertSame(0, (int) $original->cross_branch_patient_access_enabled);
        $row = DB::table('clinic_settings')->where('id', 19);
        $this->assertRejected(fn () => $row->update(['cross_branch_patient_access_enabled' => 2]));
        $this->assertRejected(fn () => $row->update(['require_patient_grant' => false]));
        $this->assertRejected(fn () => $row->update(['appointment_buffer_minutes' => 121]));
        $this->assertRejected(fn () => $row->update(['clinic_id' => 61]));
        $this->assertRejected(fn () => $row->delete());
        $this->assertRejected(fn () => DB::table('clinics')->where('id', 60)->delete());

        $row->update(['cross_branch_patient_access_enabled' => true]);
        try {
            $migration->down();
            $this->fail('Rollback accepted an enabled setting.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('before rolling back', $exception->getMessage());
        }
        $this->assertSame(1, (int) $row->value('cross_branch_patient_access_enabled'));
        $row->update(['cross_branch_patient_access_enabled' => false]);
        $migration->down();
        $this->assertEquals($original, DB::table('clinic_settings')->sole());
        $this->assertSame($objects, $this->schemaObjects());
        $this->assertRejected(fn () => $row->update(['cross_branch_patient_access_enabled' => true]));
        $migration->up();
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_setting_is_tenant_bound_signed_and_rolls_back_if_audit_detail_fails(): void
    {
        $this->ensureClinic(60);
        $this->ensureClinic(61);
        $this->withoutVite();
        DB::table('clinic_settings')->insert([
            ['clinic_id' => 60, 'created_at' => now(), 'updated_at' => now()],
            ['clinic_id' => 61, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $manager = User::factory()->create();
        config(['role-permissions.owner_user_id' => $manager->id]);
        $path = route('platform.tenants.clinic-settings.update', 60);
        $this->actingAs(User::factory()->create(['scope' => 'clinic']))->putJson($path, self::INPUT)->assertForbidden();
        $this->actingAs($manager)->putJson($path, [...self::INPUT, 'clinic_id' => 61])
            ->assertUnprocessable()->assertJsonValidationErrors('clinic_id');
        $this->put($path, self::INPUT)->assertRedirect($path)->assertInertiaFlash('toast.type', 'success');
        $this->assertDatabaseHas('clinic_settings', ['clinic_id' => 60, 'cross_branch_patient_access_enabled' => true]);
        $this->assertDatabaseHas('clinic_settings', ['clinic_id' => 61, 'cross_branch_patient_access_enabled' => false]);
        $event = AuditLog::query()->where('action', 'clinic.settings_updated')->sole();
        $audit = app(AuditTrail::class);
        $this->assertTrue($audit->verify($event));
        $this->assertSame(60, (int) $event->getRawOriginal('clinic_id'));
        $detail = (array) DB::table('audit_log_changes')->where('audit_log_id', $event->id)->sole();
        $this->assertSame('cross_branch_patient_access_enabled', $detail['field']);
        $this->assertSame('false', $detail['old_value']);
        $this->assertSame('true', $detail['new_value']);
        $this->assertTrue($audit->verifyChange($detail));

        DB::unprepared("CREATE TRIGGER fixture_refuse_audit_detail BEFORE INSERT ON audit_log_changes BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
        try {
            $this->putJson($path, [...self::INPUT, 'cross_branch_patient_access_enabled' => false])->assertInternalServerError();
        } finally {
            DB::unprepared('DROP TRIGGER fixture_refuse_audit_detail');
        }
        $this->assertDatabaseHas('clinic_settings', ['clinic_id' => 60, 'cross_branch_patient_access_enabled' => true]);
        $this->assertSame(1, AuditLog::query()->where('action', 'clinic.settings_updated')->count());
    }

    private function schemaObjects(): array
    {
        return DB::table('sqlite_schema')->where('tbl_name', 'clinic_settings')
            ->whereIn('type', ['index', 'trigger'])->orderBy('name')->pluck('sql', 'name')->all();
    }

    private function assertRejected(callable $write): void
    {
        try {
            $write();
            $this->fail('Expected SQLite to reject an invalid write.');
        } catch (QueryException $exception) {
            $this->assertSame('23000', (string) $exception->getCode());
        }
    }
}
