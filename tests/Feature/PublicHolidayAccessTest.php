<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Permissions\Permission;
use App\Models\PublicHolidays\PublicHoliday;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 093: permissions, named state actions, audit and refusals. */
class PublicHolidayAccessTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/platform/master-data/public-holidays';

    private const VIEW = Permission::VIEW_PUBLIC_HOLIDAYS;

    private const ALL = [
        Permission::VIEW_PUBLIC_HOLIDAYS, Permission::CREATE_PUBLIC_HOLIDAYS, Permission::UPDATE_PUBLIC_HOLIDAYS,
        Permission::CONFIRM_PUBLIC_HOLIDAYS, Permission::CANCEL_PUBLIC_HOLIDAYS,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['master_data.open_access' => false]);
        DB::table('countries')->insert([
            ['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true],
            ['iso2' => 'PK', 'iso3' => 'PAK', 'english_name' => 'Pakistan', 'is_active' => true],
        ]);
    }

    /** @param list<string> $codes */
    private function login(array $codes = self::ALL, string $scope = 'platform', bool $active = true): User
    {
        $user = User::factory()->create(['scope' => $scope, 'is_active' => $active]);
        if ($scope === 'platform') {
            $role = DB::table('roles')->insertGetId(['code' => 'ph_'.$user->id, 'name' => 'Holidays '.$user->id, 'scope' => 'platform', 'is_system' => false]);
            DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
            foreach ($codes as $code) {
                $permission = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
                DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
            }
        }
        $this->actingAs($user);

        return $user;
    }

    /** @return array<string, mixed> */
    private function input(string $name = 'Secret day'): array
    {
        return ['country_code' => 'AF', 'administrative_area_id' => null, 'holiday_date' => '2027-03-21', 'name' => $name];
    }

    private function stored(int $id): string
    {
        return DB::table('public_holidays')->where('id', $id)->value('status');
    }

    public function test_every_action_needs_view_and_its_own_permission(): void
    {
        $draft = PublicHoliday::factory()->create()->id;
        $cancelled = PublicHoliday::factory()->cancelled()->create()->id;
        $calls = [
            Permission::CREATE_PUBLIC_HOLIDAYS => fn () => $this->post(self::BASE, $this->input('Made')),
            Permission::UPDATE_PUBLIC_HOLIDAYS => fn () => $this->put(self::BASE."/$draft", $this->input('Edited')),
            Permission::CONFIRM_PUBLIC_HOLIDAYS => fn () => $this->patch(self::BASE."/$draft/confirm"),
            Permission::CANCEL_PUBLIC_HOLIDAYS => fn () => $this->patch(self::BASE."/$draft/cancel"),
        ];

        foreach ($calls as $permission => $call) {
            $this->login(array_values(array_diff(self::ALL, [$permission])));
            $call()->assertForbidden();
            $this->login([$permission]);
            $call()->assertForbidden();
        }
        $this->login(array_values(array_diff(self::ALL, [Permission::UPDATE_PUBLIC_HOLIDAYS])));
        $this->patch(self::BASE."/$cancelled/reopen")->assertForbidden();
        $this->assertSame(['draft', 'cancelled'], [$this->stored($draft), $this->stored($cancelled)]);

        foreach ($calls as $permission => $call) {
            $this->login([self::VIEW, $permission]);
            $call()->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->login([self::VIEW, Permission::UPDATE_PUBLIC_HOLIDAYS]);
        $this->patch(self::BASE."/$cancelled/reopen")->assertSessionHasNoErrors();
        $this->assertSame(['cancelled', 'draft'], [$this->stored($draft), $this->stored($cancelled)]);
    }

    public function test_owner_passes_and_the_switch_clinic_and_inactive_accounts_do_not(): void
    {
        $owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $owner->id]);
        $this->actingAs($owner)->get(self::BASE)->assertOk();

        config(['master_data.open_access' => true, 'role-permissions.owner_user_id' => null]);
        $this->actingAs(User::factory()->create())->get(self::BASE)->assertForbidden();
        $this->login(self::ALL, 'clinic');
        $this->get(self::BASE)->assertForbidden();
        $this->login(self::ALL, 'platform', false);
        $this->get(self::BASE)->assertForbidden();
    }

    public function test_the_page_carries_its_abilities_and_sidebar_flag(): void
    {
        $this->login([self::VIEW]);
        $this->get(self::BASE)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('abilities', ['view' => true, 'create' => false, 'update' => false, 'confirm' => false, 'cancel' => false])
            ->where('can.viewPublicHolidays', true));

        $this->login([Permission::CREATE_PUBLIC_HOLIDAYS]);
        $this->get(self::BASE)->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden'));
    }

    public function test_a_new_holiday_is_a_draft_and_the_status_and_country_cannot_be_chosen_or_moved(): void
    {
        $this->login();
        $this->post(self::BASE, $this->input() + ['status' => 'confirmed'])->assertSessionHasErrors('status');
        $this->assertDatabaseCount('public_holidays', 0);
        $this->post(self::BASE, $this->input())->assertSessionHasNoErrors();
        $id = (int) DB::table('public_holidays')->value('id');
        $this->assertSame('draft', $this->stored($id));

        $this->put(self::BASE."/$id", $this->input('Other') + ['status' => 'confirmed'])->assertSessionHasErrors('status');
        $this->put(self::BASE."/$id", ['country_code' => 'PK'] + $this->input('Other'))->assertSessionHasErrors('country_code');
        $this->assertDatabaseHas('public_holidays', ['id' => $id, 'name' => 'Secret day', 'country_code' => 'AF']);
    }

    public function test_invalid_moves_and_edits_of_a_cancelled_holiday_are_refused_and_recorded(): void
    {
        $this->login();
        $id = PublicHoliday::factory()->create()->id;

        $this->patch(self::BASE."/$id/reopen")->assertSessionHasErrors('status');
        $this->patch(self::BASE."/$id/confirm")->assertSessionHasNoErrors();
        $this->patch(self::BASE."/$id/confirm")->assertSessionHasErrors('status');
        $this->patch(self::BASE."/$id/reopen")->assertSessionHasErrors('status');
        $this->patch(self::BASE."/$id/cancel")->assertSessionHasNoErrors();
        $this->patch(self::BASE."/$id/cancel")->assertSessionHasErrors('status');
        $this->patch(self::BASE."/$id/confirm")->assertSessionHasErrors('status');
        $this->put(self::BASE."/$id", $this->input('Edited'))->assertSessionHasErrors('status');
        $this->assertSame('cancelled', $this->stored($id));

        $refused = AuditLog::where('action', 'public_holiday.write_refused')->get();
        $this->assertCount(6, $refused);
        $this->assertTrue($refused->every(fn (AuditLog $log) => $log->result === 'failure' && (int) $log->entity_id === $id));
    }

    public function test_duplicates_are_refused_on_create_edit_and_reopen(): void
    {
        $this->login();
        $this->post(self::BASE, $this->input('Nowruz'))->assertSessionHasNoErrors();
        $this->post(self::BASE, $this->input(' NOWRUZ '))->assertSessionHasErrors('name');
        $first = (int) DB::table('public_holidays')->value('id');

        $this->post(self::BASE, $this->input('Another'))->assertSessionHasNoErrors();
        $another = (int) DB::table('public_holidays')->max('id');
        $this->put(self::BASE."/$another", $this->input('Nowruz'))->assertSessionHasErrors('name');

        $this->patch(self::BASE."/$first/cancel")->assertSessionHasNoErrors();
        $this->post(self::BASE, $this->input('Nowruz'))->assertSessionHasNoErrors();
        $this->patch(self::BASE."/$first/reopen")->assertSessionHasErrors('status');
        $this->assertSame('cancelled', $this->stored($first));
    }

    public function test_audit_holds_field_names_and_states_but_no_name_or_date_and_rolls_back(): void
    {
        $this->login();
        $this->post(self::BASE, $this->input())->assertSessionHasNoErrors();
        $id = (int) DB::table('public_holidays')->value('id');
        $this->put(self::BASE."/$id", ['holiday_date' => '2027-03-22'] + $this->input('Hidden day'))->assertSessionHasNoErrors();
        $this->put(self::BASE."/$id", ['holiday_date' => '2027-03-22'] + $this->input('Hidden day'))->assertSessionHasNoErrors();
        $this->patch(self::BASE."/$id/confirm");
        $this->patch(self::BASE."/$id/cancel");
        $this->patch(self::BASE."/$id/reopen");

        $logs = AuditLog::where('entity_type', 'public_holiday')->orderBy('id')->get();
        $this->assertSame(['public_holiday.created', 'public_holiday.updated', 'public_holiday.confirmed', 'public_holiday.cancelled', 'public_holiday.reopened'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $rows = fn (string $action) => DB::table('audit_log_changes')->whereIn('audit_log_id', $logs->where('action', $action)->pluck('id'))->orderBy('field')
            ->get(['field', 'old_value', 'new_value'])->map(fn ($row) => [$row->field, $row->old_value, $row->new_value])->all();
        $this->assertSame([['holiday_date', null, 'changed'], ['name', null, 'changed']], $rows('public_holiday.updated'));
        $this->assertSame([['status', 'draft', 'confirmed']], $rows('public_holiday.confirmed'));
        $this->assertSame([['status', 'confirmed', 'cancelled']], $rows('public_holiday.cancelled'));
        $this->assertSame([['status', 'cancelled', 'draft']], $rows('public_holiday.reopened'));
        $dump = (string) json_encode([DB::table('audit_logs')->get(), DB::table('audit_log_changes')->get()]);
        foreach (['Secret day', 'Hidden day', '2027-03-21', '2027-03-22'] as $text) {
            $this->assertStringNotContainsString($text, $dump);
        }

        DB::unprepared("CREATE TRIGGER stop_holiday_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'public_holiday' BEGIN SELECT RAISE(ABORT, 'test'); END");
        $this->post(self::BASE, $this->input('Lost'))->assertServerError();
        $this->put(self::BASE."/$id", $this->input('Lost'))->assertServerError();
        $this->patch(self::BASE."/$id/confirm")->assertServerError();
        $this->assertDatabaseCount('public_holidays', 1);
        $this->assertDatabaseHas('public_holidays', ['id' => $id, 'name' => 'Hidden day', 'status' => 'draft']);
    }
}
