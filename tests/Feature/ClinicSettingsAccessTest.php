<?php

namespace Tests\Feature;

use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** T01.01 extra coverage: row identity guards and separate view and manage permissions. */
class ClinicSettingsAccessTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinic-settings';

    private const INPUT = [
        'online_booking_enabled' => true,
        'patient_portal_enabled' => false,
        'appointment_buffer_minutes' => 10,
        'default_dental_numbering_code' => 'fdi',
        'default_paper_size' => 'A4',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
    }

    public function test_a_settings_row_cannot_move_or_be_deleted(): void
    {
        $this->ensureClinic(60);
        $this->ensureClinic(61);
        $migration = require database_path('migrations/clinics/2026_11_29_020000_create_clinic_settings_table.php');
        $migration->down();
        $migration->up();
        $guard = require database_path('migrations/clinics/2026_11_29_030000_protect_clinic_settings_identity.php');
        $guard->up();

        $id = (int) DB::table('clinic_settings')->where('clinic_id', 60)->value('id');
        DB::table('clinic_settings')->where('id', $id)->update(['appointment_buffer_minutes' => 30]);
        $this->assertSame(30, (int) DB::table('clinic_settings')->where('id', $id)->value('appointment_buffer_minutes'));

        $count = DB::table('clinic_settings')->count();
        foreach ([
            fn () => DB::table('clinic_settings')->where('id', $id)->update(['clinic_id' => 61]),
            fn () => DB::table('clinic_settings')->where('id', $id)->update(['id' => 9999]),
            fn () => DB::table('clinic_settings')->where('id', $id)->delete(),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('Expected the database to reject the write.');
            } catch (QueryException) {
                $this->assertSame($count, DB::table('clinic_settings')->count());
                $this->assertSame(60, (int) DB::table('clinic_settings')->where('id', $id)->value('clinic_id'));
            }
        }
    }

    public function test_viewing_settings_does_not_allow_changing_them(): void
    {
        $this->ensureClinic(60);
        app(PermissionCatalog::class)->sync(true);
        $user = User::factory()->create();
        $roleId = DB::table('roles')->insertGetId([
            'clinic_id' => null, 'code' => 'settings_reader', 'name' => 'Settings reader', 'scope' => 'platform', 'is_system' => false,
        ]);
        DB::table('role_permissions')->insert([
            'role_id' => $roleId,
            'permission_id' => (int) DB::table('permissions')->where('code', Permission::VIEW_CLINIC_SETTINGS)->value('id'),
        ]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $roleId, 'assigned_by' => null, 'assigned_at' => now()]);
        $path = self::URL.'/60';

        $this->actingAs($user)->get(self::URL)->assertOk();
        $this->actingAs($user)->get($path)->assertOk()->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->actingAs($user)->putJson($path, [...self::INPUT, 'cross_branch_patient_access_enabled' => true])->assertForbidden();
        $this->assertSame(0, (int) DB::table('clinic_settings')->where('clinic_id', 60)->value('appointment_buffer_minutes'));

        DB::table('role_permissions')->insert([
            'role_id' => $roleId,
            'permission_id' => (int) DB::table('permissions')->where('code', Permission::MANAGE_CLINIC_SETTINGS)->value('id'),
        ]);
        $this->actingAs($user)->put($path, self::INPUT)->assertRedirect($path);
        $this->assertSame(10, (int) DB::table('clinic_settings')->where('clinic_id', 60)->value('appointment_buffer_minutes'));
    }

    public function test_clinic_settings_routes_have_no_create_or_delete(): void
    {
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->ensureClinic(60);

        $this->actingAs($owner)->post(self::URL)->assertStatus(405);
        $this->actingAs($owner)->delete(self::URL.'/60')->assertStatus(405);
    }
}
