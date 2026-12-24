<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Permissions\Permission;
use App\Models\PublicHolidays\PublicHoliday;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\PublicHolidays\PublicHolidayService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Table 093, sheet step 6: a valid create and update succeed and are audited; an invalid state change is rejected. */
class PublicHolidayAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/platform/master-data/public-holidays';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['master_data.open_access' => false]);
        DB::table('countries')->insert(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        $this->admin = User::factory()->create(['scope' => 'platform']);
        $role = DB::table('roles')->insertGetId(['code' => 'ph_acc', 'name' => 'Holidays', 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $this->admin->id, 'role_id' => $role, 'assigned_at' => now()]);
        foreach ([Permission::VIEW_PUBLIC_HOLIDAYS, Permission::CREATE_PUBLIC_HOLIDAYS, Permission::UPDATE_PUBLIC_HOLIDAYS,
            Permission::CONFIRM_PUBLIC_HOLIDAYS, Permission::CANCEL_PUBLIC_HOLIDAYS] as $code) {
            $permission = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        $this->actingAs($this->admin);
    }

    public function test_a_valid_create_and_update_succeed_and_each_is_audited_by_the_signed_actor(): void
    {
        $input = ['country_code' => 'AF', 'administrative_area_id' => null, 'holiday_date' => '2027-03-21', 'name' => 'Nowruz'];
        $this->post(self::BASE, $input)->assertRedirect()->assertSessionHasNoErrors();
        $id = (int) DB::table('public_holidays')->value('id');
        $this->put(self::BASE."/$id", ['name' => 'Nowruz (new year)'] + $input)->assertRedirect()->assertSessionHasNoErrors();
        $this->patch(self::BASE."/$id/confirm")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('public_holidays', ['id' => $id, 'name' => 'Nowruz (new year)', 'status' => 'confirmed']);

        $logs = AuditLog::where('entity_type', 'public_holiday')->orderBy('id')->get();
        $this->assertSame(['public_holiday.created', 'public_holiday.updated', 'public_holiday.confirmed'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame($this->admin->id, (int) $log->actor_id);
            $this->assertSame((string) $id, (string) $log->entity_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log), 'The audit entry is signed.');
        }
    }

    public function test_an_invalid_state_change_is_rejected_by_the_page_the_service_and_the_database(): void
    {
        $id = PublicHoliday::factory()->cancelled()->create()->id;

        // cancelled may only be reopened; it cannot go straight to confirmed.
        $this->patch(self::BASE."/$id/confirm")->assertSessionHasErrors('status');
        try {
            app(PublicHolidayService::class)->confirm($id);
            $this->fail('The service accepted an invalid state change.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('status', $error->errors());
        }
        try {
            DB::table('public_holidays')->where('id', $id)->update(['status' => 'confirmed']);
            $this->fail('The database accepted an invalid state change.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('public_holidays', $error->getMessage());
        }

        $this->assertDatabaseHas('public_holidays', ['id' => $id, 'status' => 'cancelled']);
        $refused = AuditLog::where('entity_type', 'public_holiday')->get();
        $this->assertSame(['public_holiday.write_refused', 'public_holiday.write_refused'], $refused->pluck('action')->all());
        $this->assertTrue($refused->every(fn (AuditLog $log) => $log->result === 'failure' && app(AuditTrail::class)->verify($log)));
    }
}
