<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\ExchangeRates\ExchangeRate;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\ExchangeRates\ExchangeRates;
use App\Services\RolePermissions\RolePermissionMatrixSync;
use Database\Seeders\Reference\ExchangeRateSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 145: platform management and clinic read access. */
class ExchangeRateTest extends TestCase
{
    use BuildsClinicUiAdmin;
    use RefreshDatabase;

    private const BASE = '/platform/master-data/exchange-rates';

    private const ALL = [
        Permission::VIEW_EXCHANGE_RATES, Permission::CREATE_EXCHANGE_RATES, Permission::UPDATE_EXCHANGE_RATES,
        Permission::ARCHIVE_EXCHANGE_RATES, Permission::RESTORE_EXCHANGE_RATES,
    ];

    private const INPUT = ['base_currency_code' => 'USD', 'quote_currency_code' => 'AFN', 'exchange_rate' => '70.25',
        'rate_date' => '2026-01-15', 'source_name' => 'Synthetic bank'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['master_data.open_access' => false]);
        foreach (['AFN' => true, 'USD' => true, 'EUR' => true, 'PKR' => false] as $code => $active) {
            DB::table('currencies')->insertOrIgnore(['code' => $code, 'english_name' => $code, 'minor_units' => 2, 'is_active' => $active]);
            DB::table('currencies')->where('code', $code)->update(['is_active' => $active]);
        }
    }

    /** @param list<string> $codes */
    private function platformUser(array $codes): User
    {
        $user = User::factory()->create(['scope' => 'platform']);
        $role = DB::table('roles')->insertGetId(['code' => 'fx_'.$user->id, 'name' => 'Rates '.$user->id, 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
        foreach ($codes as $code) {
            $permission = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }

        return $user;
    }

    public function test_a_valid_create_and_update_succeed_and_are_audited_with_the_old_values(): void
    {
        $admin = $this->platformUser(self::ALL);
        $this->actingAs($admin)->post(self::BASE, self::INPUT)->assertRedirect()->assertSessionHasNoErrors();
        $rate = ExchangeRate::query()->sole();
        $this->assertSame('70.2500000000', $rate->exchange_rate);

        $this->put(self::BASE."/{$rate->id}", ['exchange_rate' => '71.1234567891'] + self::INPUT)->assertSessionHasNoErrors();
        $this->assertSame('71.1234567891', $rate->refresh()->exchange_rate);

        $logs = AuditLog::where('entity_type', 'exchange_rate')->orderBy('id')->get();
        $this->assertSame(['exchange_rate.created', 'exchange_rate.updated'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame($admin->id, (int) $log->actor_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $change = DB::table('audit_log_changes')->where('audit_log_id', $logs[1]->id)->get();
        $this->assertCount(1, $change);
        $this->assertStringContainsString('70.2500000000', (string) json_encode($change[0]));

        // Saving the same values again records nothing.
        $this->put(self::BASE."/{$rate->id}", ['exchange_rate' => '71.1234567891'] + self::INPUT)->assertSessionHasNoErrors();
        $this->assertSame(2, AuditLog::where('entity_type', 'exchange_rate')->count());
    }

    public function test_invalid_rates_are_refused_and_nothing_is_stored(): void
    {
        $this->actingAs($this->platformUser(self::ALL));
        $tomorrow = now('Pacific/Kiritimati')->addDay()->toDateString();
        foreach ([
            'quote_currency_code' => [['quote_currency_code' => 'USD'], ['quote_currency_code' => 'PKR'], ['quote_currency_code' => 'ZZZ']],
            'exchange_rate' => [['exchange_rate' => '0'], ['exchange_rate' => '-1'], ['exchange_rate' => '1e3'],
                ['exchange_rate' => '1.00000000001'], ['exchange_rate' => '12345678901']],
            'rate_date' => [['rate_date' => $tomorrow], ['rate_date' => '2026-02-30']],
            'source_name' => [['source_name' => '   '], ['source_name' => str_repeat('a', 181)]],
        ] as $field => $cases) {
            foreach ($cases as $change) {
                $this->post(self::BASE, $change + self::INPUT)->assertSessionHasErrors($field);
            }
        }
        $this->assertDatabaseCount('exchange_rates', 0);
    }

    public function test_one_live_rate_per_pair_date_and_source_and_no_inverse_is_made(): void
    {
        $this->actingAs($this->platformUser(self::ALL));
        $this->post(self::BASE, self::INPUT)->assertSessionHasNoErrors();
        $this->post(self::BASE, ['source_name' => ' SYNTHETIC BANK ', 'exchange_rate' => '72'] + self::INPUT)->assertSessionHasErrors('source_name');
        $this->post(self::BASE, ['source_name' => 'Another source'] + self::INPUT)->assertSessionHasNoErrors();
        $this->post(self::BASE, ['rate_date' => '2026-01-16'] + self::INPUT)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('exchange_rates', 3);
        $this->assertDatabaseMissing('exchange_rates', ['base_currency_code' => 'AFN']);
    }

    public function test_archive_checks_holds_both_currency_codes_and_actual_references(): void
    {
        $this->actingAs($this->platformUser(self::ALL));
        $rate = ExchangeRate::factory()->create();
        $url = self::BASE."/{$rate->id}/archive";
        $error = ['rate' => 'This exchange rate is protected or in use.'];
        config(['exchange_rates.held_ids' => [$rate->id]]);
        $this->patch($url)->assertSessionHasErrors($error);
        config(['exchange_rates.held_ids' => []]);
        foreach (['USD', 'AFN'] as $code) {
            config(['exchange_rates.protected_codes' => [$code]]);
            $this->patch($url)->assertSessionHasErrors($error);
        }
        config(['exchange_rates.protected_codes' => []]);
        DB::statement('CREATE TABLE rate_usage (rate_id BIGINT REFERENCES exchange_rates(id))');
        DB::table('rate_usage')->insert(['rate_id' => $rate->id]);
        $this->patch($url)->assertSessionHasErrors($error);
        $this->assertSame(4, AuditLog::where('action', 'exchange_rate.write_refused')->count());
        $this->assertFalse($rate->refresh()->trashed());

        $other = ExchangeRate::factory()->create();
        $this->patch(self::BASE."/{$other->id}/archive")->assertSessionHasNoErrors();
        $this->assertTrue($other->refresh()->trashed());
        $this->assertSame(1, AuditLog::where('action', 'exchange_rate.archived')->count());
    }

    public function test_archive_and_restore_keep_the_row_and_refuse_conflicts(): void
    {
        $this->actingAs($this->platformUser(self::ALL));
        $this->post(self::BASE, self::INPUT);
        $id = ExchangeRate::query()->sole()->id;

        $this->patch(self::BASE."/$id/archive")->assertSessionHasNoErrors();
        $this->put(self::BASE."/$id", self::INPUT)->assertSessionHasErrors('rate');
        $this->patch(self::BASE."/$id/archive")->assertSessionHasErrors('rate');

        // An equal live rate, then a retired currency, each block the restore.
        $this->post(self::BASE, self::INPUT)->assertSessionHasNoErrors();
        $this->patch(self::BASE."/$id/restore")->assertSessionHasErrors('rate');
        $newer = ExchangeRate::query()->sole()->id;
        $this->patch(self::BASE."/$newer/archive");
        DB::table('currencies')->where('code', 'USD')->update(['is_active' => false]);
        $this->patch(self::BASE."/$id/restore")->assertSessionHasErrors('rate');
        DB::table('currencies')->where('code', 'USD')->update(['is_active' => true]);
        $this->patch(self::BASE."/$id/restore")->assertSessionHasNoErrors();

        $this->assertDatabaseCount('exchange_rates', 2);
        $this->assertSame($id, ExchangeRate::query()->sole()->id);
        $this->assertSame(1, AuditLog::where('action', 'exchange_rate.restored')->count());
        $this->assertGreaterThan(0, AuditLog::where('action', 'exchange_rate.write_refused')->where('result', 'failure')->count());
    }

    public function test_a_currency_retired_later_stays_on_the_rates_that_use_it(): void
    {
        $this->actingAs($this->platformUser(self::ALL));
        $this->post(self::BASE, self::INPUT);
        $id = ExchangeRate::query()->sole()->id;
        DB::table('currencies')->where('code', 'USD')->update(['is_active' => false]);

        $this->put(self::BASE."/$id", ['exchange_rate' => '69'] + self::INPUT)->assertSessionHasNoErrors();
        $this->post(self::BASE, ['rate_date' => '2026-01-17'] + self::INPUT)->assertSessionHasErrors('base_currency_code');
    }

    public function test_each_action_needs_its_permission_and_clinic_accounts_are_refused(): void
    {
        $id = ExchangeRate::factory()->create()->id;
        $this->get(self::BASE)->assertRedirect('/login');
        $this->actingAs($this->platformUser([]))->get(self::BASE)->assertForbidden();

        $viewer = $this->platformUser([Permission::VIEW_EXCHANGE_RATES]);
        $this->actingAs($viewer)->get(self::BASE)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('platform/master-data/exchange-rates/index')
            ->where('abilities', ['create' => false, 'update' => false, 'archive' => false, 'restore' => false]));
        $this->post(self::BASE, self::INPUT)->assertForbidden();
        $this->put(self::BASE."/$id", self::INPUT)->assertForbidden();
        $this->patch(self::BASE."/$id/archive")->assertForbidden();
        $this->patch(self::BASE."/$id/restore")->assertForbidden();
        $this->delete(self::BASE."/$id")->assertStatus(405);

        $this->actingAs(User::factory()->create(['scope' => 'clinic']))->get(self::BASE)->assertForbidden();
        $this->assertDatabaseCount('exchange_rates', 1);
    }

    public function test_role_matrix_grants_only_clinic_view_access_to_the_selected_roles(): void
    {
        $this->clinicUiAdmin();
        $sync = app(RolePermissionMatrixSync::class);
        $sync->sync(true, false);

        $grants = DB::table('role_permissions as rp')
            ->join('roles as r', 'r.id', '=', 'rp.role_id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('r.scope', 'clinic')->where('p.code', 'like', '%.exchange_rates.%')
            ->get(['r.code as role', 'p.code as permission']);
        $this->assertEqualsCanonicalizing(
            ['clinic_admin', 'clinic_sub_admin', 'receptionist', 'dentist', 'finance_cashier'],
            $grants->pluck('role')->all()
        );
        $this->assertSame([Permission::VIEW_CLINIC_EXCHANGE_RATES], $grants->pluck('permission')->unique()->all());
        $this->assertSame(['add' => [], 'remove' => []], $sync->sync(false, false));
    }

    public function test_clinic_staff_and_clinicians_need_a_current_grant_and_can_only_read_live_rates(): void
    {
        $admin = $this->clinicUiAdmin();
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $url = '/clinic/50/exchange-rates';
        $this->get($url)->assertRedirect('/login');
        $live = ExchangeRate::factory()->create();
        ExchangeRate::factory()->create(['deleted_at' => now()]);
        foreach (['receptionist', 'dentist'] as $code) {
            $user = User::factory()->create(['scope' => 'clinic']);
            $membership = DB::table('user_branch_memberships')->insertGetId([
                'clinic_id' => 50, 'branch_id' => DB::table('clinic_branches')->where('clinic_id', 50)->value('id'),
                'user_id' => $user->id, 'status' => 'active', 'starts_at' => now()->utc()->subDay()->format('Y-m-d H:i:s'),
            ]);
            $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => $code])->value('id');
            DB::table('user_branch_roles')->insert(['membership_id' => $membership, 'role_id' => $role, 'assigned_by' => $admin->id]);
            $this->actingAs($user)->get($url)->assertForbidden()->assertInertia(fn (Assert $page) => $page
                ->component('errors/forbidden')->missing('rates')->where('clinicContext.exchangeRates', false));

            DB::table('role_permissions')->insert(['role_id' => $role,
                'permission_id' => Permission::where('code', Permission::VIEW_CLINIC_EXCHANGE_RATES)->value('id')]);
            foreach (['all', 'archived'] as $state) {
                $this->get($url.'?state='.$state)->assertOk()->assertInertia(fn (Assert $page) => $page
                    ->component('platform/master-data/exchange-rates/index')->where('clinicId', 50)
                    ->where('clinicContext.exchangeRates', true)->where('filters.state', 'live')
                    ->where('rates.total', 1)->where('rates.data.0.id', $live->id)
                    ->where('abilities', ['create' => false, 'update' => false, 'archive' => false, 'restore' => false]));
            }
            $this->get('/clinic/51/exchange-rates')->assertForbidden();
            $this->post($url, self::INPUT)->assertStatus(405);
            $this->get(self::BASE)->assertForbidden();
            $this->post(self::BASE, self::INPUT)->assertForbidden();
            $this->put(self::BASE."/{$live->id}", self::INPUT)->assertForbidden();
            $this->patch(self::BASE."/{$live->id}/archive")->assertForbidden();
            $this->patch(self::BASE."/{$live->id}/restore")->assertForbidden();
            DB::table('user_branch_memberships')->where('id', $membership)->update(['ends_at' => now()->utc()->subHour()->format('Y-m-d H:i:s')]);
            $this->get($url)->assertForbidden();
        }
        $this->assertDatabaseCount('exchange_rates', 2);
        $this->assertSame(0, AuditLog::where('entity_type', 'exchange_rate')->count());
    }

    public function test_pagination_preserves_search_and_sort_order(): void
    {
        $this->actingAs($this->platformUser([Permission::VIEW_EXCHANGE_RATES]));
        foreach (range(1, 21) as $number) {
            ExchangeRate::factory()->create(['source_name' => sprintf('Bank %02d', $number)]);
        }
        ExchangeRate::factory()->create(['source_name' => 'Other']);
        $first = $this->get(self::BASE.'?q=bank&sort=source_name&dir=asc')->assertInertia(fn (Assert $page) => $page
            ->where('rates.total', 21)->has('rates.data', 20)->where('rates.data.0.source_name', 'Bank 01'));
        $this->get($first->inertiaProps('rates.next_page_url'))->assertInertia(fn (Assert $page) => $page
            ->has('rates.data', 1)->where('rates.data.0.source_name', 'Bank 21')->where('rates.next_page_url', null));
    }

    public function test_the_list_filters_searches_and_sorts(): void
    {
        $this->actingAs($this->platformUser(self::ALL));
        ExchangeRate::factory()->create(['source_name' => 'Old bank', 'rate_date' => '2026-01-01']);
        ExchangeRate::factory()->create(['base_currency_code' => 'EUR', 'source_name' => 'New_bank', 'rate_date' => '2026-03-01']);
        $archived = ExchangeRate::factory()->create(['source_name' => 'Gone']);
        app(ExchangeRates::class)->archive(auth()->user(), $archived->id);

        foreach ([
            '' => ['New_bank', 'Old bank'], '?dir=asc' => ['Old bank', 'New_bank'], '?base=EUR' => ['New_bank'],
            '?q=old' => ['Old bank'], '?q=eur' => ['New_bank'], '?q=_' => ['New_bank'],
            '?from=2026-02-01' => ['New_bank'], '?to=2026-02-01' => ['Old bank'], '?state=archived' => ['Gone'],
        ] as $query => $sources) {
            $this->get(self::BASE.$query)->assertInertia(fn (Assert $page) => $page
                ->where('rates.data', fn (Collection $rows) => $rows->pluck('source_name')->all() === $sources));
        }
    }

    public function test_the_database_guards_the_rows_without_the_service(): void
    {
        $id = ExchangeRate::factory()->create(['source_name' => 'Guarded'])->id;
        $row = ['base_currency_code' => 'USD', 'quote_currency_code' => 'AFN', 'exchange_rate' => 70, 'rate_date' => '2026-01-20', 'source_name' => 'Raw'];
        foreach ([['exchange_rate' => 0], ['exchange_rate' => 'abc'], ['quote_currency_code' => 'USD'], ['quote_currency_code' => 'ZZZ'],
            ['rate_date' => '2026-02-30'], ['source_name' => '  '], ['source_name' => 'GUARDED', 'rate_date' => '2026-01-15'], ['id' => $id]] as $change) {
            $this->assertRefused(fn () => DB::table('exchange_rates')->insert($change + $row));
        }
        $this->assertRefused(fn () => DB::table('exchange_rates')->where('id', $id)->delete());
        $this->assertDatabaseCount('exchange_rates', 1);
    }

    public function test_the_demo_seeder_is_marked_and_runs_once(): void
    {
        $this->seed(ExchangeRateSeeder::class);
        $this->seed(ExchangeRateSeeder::class);
        $this->assertSame('Demo data (not a real rate)', ExchangeRate::query()->sole()->source_name);
    }

    private function assertRefused(callable $write): void
    {
        try {
            $write();
            $this->fail('The database accepted an invalid write.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
