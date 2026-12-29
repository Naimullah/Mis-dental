<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\FinancialAccount;
use App\Models\Finance\FinancialTransfer;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Finance\AccountBalanceService;
use Database\Seeders\Finance\FinancialTransferSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class FinancialTransferTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/financial-transfers';

    private const CODES = ['clinic.financial_transfers.view', 'clinic.financial_transfers.create', 'clinic.financial_transfers.update',
        'clinic.financial_transfers.post', 'clinic.financial_transfers.reverse'];

    private User $actor;

    private int $entity;

    private int $branch;

    private int $second;

    private FinancialAccount $cash;

    private FinancialAccount $bank;

    private FinancialAccount $dollars;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->grant('clinic_admin', ...self::CODES);
        $this->actingAs($this->actor);
        $main = DB::table('clinic_branches')->where('clinic_id', 50)->first();
        $this->branch = (int) $main->id;
        $this->entity = (int) $main->legal_entity_id;
        $this->second = DB::table('clinic_branches')->insertGetId([
            'clinic_id' => 50, 'code' => 'TWO', 'name' => 'TWO', 'status' => 'active', 'time_zone' => 'Asia/Kabul',
            'is_main_branch' => false, 'country_iso2' => 'AF', 'currency_code' => 'AFN', 'default_locale_code' => 'en', 'legal_entity_id' => $this->entity,
        ]);
        $this->member($this->actor, $this->second, 'clinic_admin');
        DB::table('currencies')->insertOrIgnore(['code' => 'USD', 'english_name' => 'US dollar', 'minor_units' => 2, 'is_active' => true]);
        $this->cash = $this->account(['code' => 'CASH']);
        $this->bank = $this->account(['code' => 'BANK', 'account_type' => 'bank']);
        $this->dollars = $this->account(['code' => 'USD', 'currency_code' => 'USD']);
        $this->balance($this->cash, '1000');
    }

    private function grant(string $role, string ...$codes): void
    {
        $id = DB::table('roles')->where(['scope' => 'clinic', 'code' => $role])->value('id');
        foreach ($codes as $code) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $id, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
    }

    private function member(User $user, int $branch, string $roleCode): void
    {
        $membership = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => 50, 'branch_id' => $branch, 'user_id' => $user->id,
            'status' => 'active', 'starts_at' => now()->utc()->subDay()->format('Y-m-d H:i:s')]);
        DB::table('user_branch_roles')->insert(['membership_id' => $membership, 'assigned_by' => $this->actor->id,
            'role_id' => DB::table('roles')->where(['scope' => 'clinic', 'code' => $roleCode])->value('id')]);
    }

    /** @param array<string, mixed> $overrides */
    private function account(array $overrides = []): FinancialAccount
    {
        return FinancialAccount::factory()->create($overrides + ['clinic_id' => 50, 'legal_entity_id' => $this->entity,
            'branch_id' => $this->branch, 'created_by' => $this->actor->id]);
    }

    private function balance(FinancialAccount $account, string $amount): void
    {
        DB::table('account_balances')->insert(['clinic_id' => $account->clinic_id, 'financial_account_id' => $account->id,
            'balance' => $amount, 'updated_at' => now()->utc()]);
    }

    /** @phpstan-impure Reads the current balance after each workflow action. */
    private function balanceOf(FinancialAccount $account): float
    {
        return (float) DB::table('account_balances')->where('financial_account_id', $account->id)->value('balance');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return $overrides + ['from_account_id' => $this->cash->id, 'to_account_id' => $this->bank->id, 'from_amount' => '250',
            'transferred_on' => '2026-01-15', 'idempotency_key' => 'form-1'];
    }

    private function make(): FinancialTransfer
    {
        $this->postJson(self::URL, $this->input())->assertStatus(302);

        return FinancialTransfer::query()->latest('id')->firstOrFail();
    }

    /** @return TestResponse<Response> */
    private function move(FinancialTransfer $transfer, string $action): TestResponse
    {
        return $this->postJson(self::URL."/{$transfer->id}/{$action}", $action === 'post' ? [] : ['reason' => 'Wrong account']);
    }

    public function test_create_and_update_are_numbered_audited_and_move_nothing(): void
    {
        $transfer = $this->make();
        $this->assertSame(['TR-000001', '250.0000', '250.0000', 'AFN', 'AFN', '1.0000000000'], [$transfer->transfer_no, $transfer->from_amount,
            $transfer->to_amount, $transfer->from_currency_code, $transfer->to_currency_code, $transfer->exchange_rate_snapshot]);

        $change = $this->input(['from_amount' => '300.006']);
        unset($change['idempotency_key']);
        $this->putJson(self::URL.'/'.$transfer->id, $change)->assertStatus(302);
        $this->assertSame('300.0100', $transfer->refresh()->from_amount);
        $this->assertSame(1000.0, $this->balanceOf($this->cash));

        foreach (['created', 'updated'] as $event) {
            $log = AuditLog::query()->where('action', 'clinic.financial_transfer_'.$event)->latest('id')->firstOrFail();
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->get(self::URL)->assertOk()->assertInertia(fn (Assert $page) => $page->component('clinic/financial-transfers/index')
            ->where('transfers.data.0.transfer_no', 'TR-000001')->where('transfers.data.0.can_post', true)->has('createAccounts', 3));
        $this->get(self::URL.'?q=000009')->assertInertia(fn (Assert $page) => $page->has('transfers.data', 0));
        $this->get(self::URL.'?account='.$this->dollars->id)->assertInertia(fn (Assert $page) => $page->has('transfers.data', 0));
        $this->get(self::URL.'?from=2026-01-15&to=2026-01-15&status=pending')->assertInertia(fn (Assert $page) => $page->has('transfers.data', 1));
    }

    public function test_the_same_form_makes_one_transfer_and_a_number_cannot_repeat(): void
    {
        $transfer = $this->make();
        $this->postJson(self::URL, $this->input())->assertStatus(302);
        $this->assertSame(1, FinancialTransfer::query()->count());
        $this->postJson(self::URL, $this->input(['from_amount' => '251']))->assertStatus(422)->assertJsonValidationErrors('idempotency_key');

        try {
            FinancialTransfer::factory()->create(['clinic_id' => 50, 'transfer_no' => $transfer->transfer_no,
                'from_account_id' => $this->cash->id, 'to_account_id' => $this->bank->id]);
            $this->fail('A duplicate number was stored.');
        } catch (QueryException) {
            $this->assertDatabaseCount('financial_transfers', 1);
        }
    }

    public function test_posting_and_reversing_move_both_balances_together(): void
    {
        $transfer = $this->make();
        $this->move($transfer, 'post')->assertStatus(302);
        $this->assertSame([750.0, 250.0], [$this->balanceOf($this->cash), $this->balanceOf($this->bank)]);
        $this->assertSame('250.0000', app(AccountBalanceService::class)->rebuild(50, $this->bank->id));
        $this->move($transfer, 'post')->assertStatus(422);
        $this->move($transfer, 'cancel')->assertStatus(422);
        $this->assertSame([750.0, 250.0], [$this->balanceOf($this->cash), $this->balanceOf($this->bank)]);

        $this->move($transfer, 'reverse')->assertStatus(302);
        $this->assertSame([1000.0, 0.0], [$this->balanceOf($this->cash), $this->balanceOf($this->bank)]);
        $this->move($transfer, 'reverse')->assertStatus(422);
        $this->move($transfer, 'post')->assertStatus(422);
        $this->assertSame([1000.0, 0.0], [$this->balanceOf($this->cash), $this->balanceOf($this->bank)]);
        foreach (['posted', 'reversed'] as $event) {
            $log = AuditLog::query()->where('action', 'clinic.financial_transfer_'.$event)->sole();
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_balances_stay_when_money_is_missing_and_a_pending_one_can_be_cancelled(): void
    {
        $this->postJson(self::URL, $this->input(['from_amount' => '5000']))->assertStatus(302);
        $large = FinancialTransfer::query()->firstOrFail();
        $this->move($large, 'post')->assertStatus(422);
        $this->assertSame(1000.0, $this->balanceOf($this->cash));
        $this->assertSame('pending', $large->refresh()->status->value);
        $this->move($large, 'cancel')->assertStatus(302);
        $this->assertSame('reversed', $large->refresh()->status->value);

        $this->postJson(self::URL, $this->input(['idempotency_key' => 'form-2']))->assertStatus(302);
        $spent = FinancialTransfer::query()->latest('id')->firstOrFail();
        $this->move($spent, 'post')->assertStatus(302);
        DB::table('account_balances')->where('financial_account_id', $this->bank->id)->update(['balance' => '10']);
        $this->move($spent, 'reverse')->assertStatus(422);
        $this->assertSame([750.0, 10.0], [$this->balanceOf($this->cash), $this->balanceOf($this->bank)]);
        $this->assertSame('posted', $spent->refresh()->status->value);
    }

    public function test_two_currencies_keep_both_amounts_and_the_rate(): void
    {
        $input = $this->input(['to_account_id' => $this->dollars->id, 'from_amount' => '700']);
        $this->postJson(self::URL, $input)->assertStatus(422)->assertJsonValidationErrors('to_amount');
        $this->postJson(self::URL, $input + ['to_amount' => '10.004'])->assertStatus(302);
        $transfer = FinancialTransfer::query()->firstOrFail();
        $this->assertSame(['10.0000', 'USD', '0.0142857143'], [$transfer->to_amount, $transfer->to_currency_code, $transfer->exchange_rate_snapshot]);
        $this->move($transfer, 'post')->assertStatus(302);
        $this->assertSame([300.0, 10.0], [$this->balanceOf($this->cash), $this->balanceOf($this->dollars)]);

        $this->postJson(self::URL, $this->input(['to_amount' => '251', 'idempotency_key' => 'form-2']))->assertStatus(422)->assertJsonValidationErrors('to_amount');
        $this->postJson(self::URL, $this->input(['from_amount' => '0', 'idempotency_key' => 'form-3']))->assertStatus(422)->assertJsonValidationErrors('from_amount');
        $this->postJson(self::URL, $this->input(['status' => 'posted', 'idempotency_key' => 'form-4']))->assertStatus(422)->assertJsonValidationErrors('status');
    }

    public function test_currency_rounding_precedes_rate_calculation_and_retries_move_money_once(): void
    {
        DB::table('currencies')->insert([
            ['code' => 'JPY', 'english_name' => 'Yen', 'minor_units' => 0, 'is_active' => true],
            ['code' => 'KWD', 'english_name' => 'Kuwaiti dinar', 'minor_units' => 3, 'is_active' => true],
        ]);
        $yen = $this->account(['code' => 'JPY', 'currency_code' => 'JPY']);
        $dinar = $this->account(['code' => 'KWD', 'currency_code' => 'KWD']);
        $this->balance($yen, '10');
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('createAccounts', fn (Collection $accounts) => $accounts->firstWhere('id', $yen->id)['minor_units'] === 0)
            ->where('updateAccounts', fn (Collection $accounts) => $accounts->firstWhere('id', $dinar->id)['minor_units'] === 3));
        $input = $this->input(['from_account_id' => $yen->id, 'to_account_id' => $dinar->id,
            'from_amount' => '2.5', 'to_amount' => '1.2345']);
        $this->postJson(self::URL, $input)->assertRedirect();
        $transfer = FinancialTransfer::query()->sole();
        $this->assertSame(['3.0000', '1.2350', '0.4116666667'], [
            $transfer->from_amount, $transfer->to_amount, $transfer->exchange_rate_snapshot,
        ]);
        $this->move($transfer, 'post')->assertRedirect();
        $this->postJson(self::URL, $input)->assertRedirect();
        $this->assertSame([7.0, 1.235], [$this->balanceOf($yen), $this->balanceOf($dinar)]);
        $this->move($transfer, 'reverse')->assertRedirect();
        $this->postJson(self::URL, $input)->assertRedirect();
        $this->assertSame([10.0, 0.0], [$this->balanceOf($yen), $this->balanceOf($dinar)]);
        $this->assertSame('reversed', FinancialTransfer::query()->sole()->status->value);
        $this->assertSame(1, AuditLog::query()->where('action', 'clinic.financial_transfer_created')->count());
    }

    public function test_sqlite_rate_precision_loss_rolls_back_creation_and_edit(): void
    {
        $input = $this->input(['to_account_id' => $this->dollars->id, 'from_amount' => '3', 'to_amount' => '2000000000']);
        $this->postJson(self::URL, $input)->assertUnprocessable()->assertJsonValidationErrors('to_amount');
        $this->assertDatabaseCount('financial_transfers', 0);
        $transfer = $this->make();
        unset($input['idempotency_key']);
        $this->putJson(self::URL.'/'.$transfer->id, $input)->assertUnprocessable()->assertJsonValidationErrors('to_amount');
        $this->assertSame('1.0000000000', $transfer->refresh()->exchange_rate_snapshot);
        $this->assertSame($this->bank->id, $transfer->to_account_id);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'clinic.financial_transfer_updated']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.financial_transfer_update_refused', 'result' => 'failure']);
    }

    public function test_accounts_must_be_two_usable_ones_of_this_clinic_and_entity(): void
    {
        $this->postJson(self::URL, $this->input(['to_account_id' => $this->cash->id]))->assertStatus(422)->assertJsonValidationErrors('to_account_id');
        $this->postJson(self::URL, $this->input(['to_account_id' => $this->bank->id + 999]))->assertStatus(422)->assertJsonValidationErrors('to_account_id');
        $this->bank->forceFill(['is_active' => false])->save();
        $this->postJson(self::URL, $this->input())->assertStatus(422)->assertJsonValidationErrors('to_account_id');
        $this->assertSame(0, FinancialTransfer::query()->count());
    }

    public function test_other_clinics_and_users_without_both_accounts_are_refused(): void
    {
        $other = $this->account(['code' => 'OTHER', 'branch_id' => $this->second]);
        $transfer = $this->make();
        $this->postJson('/clinic/999/financial-transfers', $this->input())->assertStatus(404);
        $this->putJson(self::URL.'/999', $this->input(['idempotency_key' => null]))->assertStatus(422);

        $user = User::factory()->create(['scope' => 'clinic', 'is_active' => true]);
        DB::table('roles')->insert(['code' => 'ft_'.$user->id, 'name' => 'Transfers', 'scope' => 'clinic', 'clinic_id' => 50, 'is_system' => false]);
        $this->member($user, $this->second, 'ft_'.$user->id);
        $this->grant('ft_'.$user->id, ...self::CODES);
        $this->actingAs($user);
        $this->get(self::URL)->assertOk()->assertInertia(fn (Assert $page) => $page->has('transfers.data', 0)->has('createAccounts', 1));
        foreach (['post', 'cancel', 'reverse'] as $action) {
            $this->move($transfer, $action)->assertStatus(403);
        }
        $this->postJson(self::URL, $this->input(['from_account_id' => $other->id, 'idempotency_key' => 'form-2']))->assertStatus(403);

        $this->actingAs(User::factory()->create(['scope' => 'clinic', 'is_active' => true]));
        $this->get(self::URL)->assertStatus(403);
        $this->postJson(self::URL, $this->input())->assertStatus(403);
        $this->assertSame('pending', $transfer->refresh()->status->value);
    }

    public function test_two_clinics_can_reuse_numbers_and_keys_but_cannot_share_accounts_or_transfers(): void
    {
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $entity = DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => 51, 'country_code' => 'AF', 'legal_name' => 'Other clinic',
            'registration_number' => 'OTHER-51', 'registration_status' => 'registered',
            'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $other = ['clinic_id' => 51, 'legal_entity_id' => $entity, 'branch_id' => null];
        $source = $this->account($other + ['code' => 'CASH']);
        $target = $this->account($other + ['code' => 'BANK']);
        $this->balance($source, '600');
        $foreign = FinancialTransfer::factory()->create([
            'clinic_id' => 51, 'from_account_id' => $source->id, 'to_account_id' => $target->id,
            'transfer_no' => 'TR-000001', 'idempotency_key' => 'form-1',
        ]);
        $local = $this->make();
        $this->assertSame($foreign->transfer_no, $local->transfer_no);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('transfers.total', 1)
            ->where('transfers.data.0.id', $local->id)->has('accounts', 3)->has('createAccounts', 3)->has('updateAccounts', 3));
        $this->get('/clinic/51/financial-transfers')->assertForbidden();
        foreach (['from_account_id' => $source->id, 'to_account_id' => $target->id] as $field => $id) {
            $data = $this->input([$field => $id, 'idempotency_key' => 'attempt']);
            $this->postJson(self::URL, $data)->assertUnprocessable()->assertJsonValidationErrors($field);
            unset($data['idempotency_key']);
            $this->putJson(self::URL.'/'.$local->id, $data)->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $edit = $this->input();
        unset($edit['idempotency_key']);
        $this->putJson(self::URL.'/'.$foreign->id, $edit)->assertNotFound();
        $this->putJson('/clinic/51/financial-transfers/'.$foreign->id, $edit)->assertForbidden();
        foreach (['post', 'cancel', 'reverse'] as $action) {
            $this->move($foreign, $action)->assertNotFound();
            $this->postJson('/clinic/51/financial-transfers/'.$foreign->id.'/'.$action, ['reason' => 'Refused'])->assertForbidden();
        }
        $this->assertSame('pending', $foreign->refresh()->status->value);
        $this->assertSame([600.0, 0.0], [$this->balanceOf($source), $this->balanceOf($target)]);
        $this->assertDatabaseCount('financial_transfers', 2);
    }

    public function test_filtered_search_preserves_sort_and_page_links(): void
    {
        $this->make();
        foreach (range(1, 21) as $number) {
            FinancialTransfer::factory()->create([
                'clinic_id' => 50, 'transfer_no' => sprintf('MATCH-%02d', $number),
                'from_account_id' => $this->cash->id, 'to_account_id' => $this->bank->id,
                'from_amount' => $number, 'to_amount' => $number,
            ]);
        }
        $url = self::URL.'?q=match&from=2026-01-28&to=2026-01-28&status=pending&account='.$this->bank->id.'&sort=from_amount&dir=asc';
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('transfers.total', 21)
            ->has('transfers.data', 20)->where('transfers.data.0.transfer_no', 'MATCH-01'));
        $this->get($url.'&page=2')->assertInertia(fn (Assert $page) => $page->has('transfers.data', 1)
            ->where('transfers.data.0.transfer_no', 'MATCH-21')
            ->where('transfers.prev_page_url', fn (string $link) => str_contains($link, 'q=match') && str_contains($link, 'sort=from_amount')));
    }

    public function test_the_database_keeps_rows_and_freezes_posted_values(): void
    {
        $transfer = $this->make();
        $refused = function (callable $write): void {
            try {
                $write();
                $this->fail('The database accepted a forbidden write.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        };
        $row = DB::table('financial_transfers')->where('id', $transfer->id);
        $refused(fn () => $row->clone()->delete());
        $refused(fn () => $row->clone()->update(['transfer_no' => 'TR-9']));
        $refused(fn () => $row->clone()->update(['to_account_id' => $this->dollars->id]));
        $refused(fn () => $row->clone()->update(['to_amount' => 1]));
        $this->move($transfer, 'post')->assertStatus(302);
        $refused(fn () => $row->clone()->update(['status' => 'pending']));
        $refused(fn () => $row->clone()->update(['from_amount' => 1, 'to_amount' => 1]));
        $this->move($transfer, 'reverse')->assertStatus(302);
        $refused(fn () => $row->clone()->update(['status' => 'posted']));
    }

    public function test_the_demo_seeder_adds_one_pending_transfer_once(): void
    {
        $this->seed(FinancialTransferSeeder::class);
        $this->seed(FinancialTransferSeeder::class);
        $this->assertSame(['pending'], DB::table('financial_transfers')->pluck('status')->all());
    }
}
