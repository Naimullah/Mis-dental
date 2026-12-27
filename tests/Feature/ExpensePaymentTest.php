<?php

namespace Tests\Feature;

use App\Models\Finance\Expense;
use App\Models\Finance\ExpensePayment;
use App\Models\Users\User;
use App\Services\Finance\AccountBalanceService;
use Database\Seeders\Finance\ExpensePaymentSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class ExpensePaymentTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const CODES = ['clinic.expenses.view', 'clinic.expenses.approve', 'clinic.expenses.void', 'clinic.expense_payments.view',
        'clinic.expense_payments.create', 'clinic.expense_payments.update', 'clinic.expense_payments.post', 'clinic.expense_payments.reverse'];

    private User $actor;

    private Expense $expense;

    private int $branch;

    private int $category;

    private int $account;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->grant('clinic_admin', ...self::CODES);
        $this->actingAs($this->actor);
        $this->branch = (int) DB::table('clinic_branches')->where('clinic_id', 50)->value('id');
        $this->category = $this->category(50, 'RENT');
        $this->account = $this->account('CASH');
        DB::table('account_balances')->insert(['clinic_id' => 50, 'financial_account_id' => $this->account, 'balance' => '1000', 'updated_at' => now()]);
        $this->expense = $this->approved('100.0000');
        $this->url = $this->url($this->expense);
    }

    private function grant(string $role, string ...$codes): void
    {
        $id = DB::table('roles')->where(['scope' => 'clinic', 'code' => $role])->value('id');
        foreach ($codes as $code) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $id, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
    }

    private function branch(int $clinic, string $code): int
    {
        return DB::table('clinic_branches')->insertGetId([
            'clinic_id' => $clinic, 'code' => $code, 'name' => $code, 'status' => 'active', 'time_zone' => 'Asia/Kabul',
            'is_main_branch' => false, 'country_iso2' => 'AF', 'currency_code' => 'AFN', 'default_locale_code' => 'en',
            'legal_entity_id' => $this->legalEntity($clinic),
        ]);
    }

    private function legalEntity(int $clinic): int
    {
        $id = DB::table('clinic_legal_entities')->where('clinic_id', $clinic)->value('id');

        return (int) ($id ?? DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => 'Other Ltd', 'registration_number' => 'OTHER-'.$clinic,
            'registration_status' => 'registered', 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    private function category(int $clinic, string $code): int
    {
        return DB::table('expense_categories')->insertGetId(['clinic_id' => $clinic, 'code' => $code, 'name' => ucfirst(strtolower($code))]);
    }

    /** A user with a role at one branch only, who is not a clinic administrator. */
    private function branchUser(int $branch, string ...$codes): User
    {
        $user = User::factory()->create(['scope' => 'clinic', 'is_active' => true]);
        $membership = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => 50, 'branch_id' => $branch, 'user_id' => $user->id,
            'status' => 'active', 'starts_at' => now()->utc()->subDay()->format('Y-m-d H:i:s')]);
        $role = DB::table('roles')->insertGetId(['code' => 'exp_'.$user->id, 'name' => 'Expense '.$user->id, 'scope' => 'clinic', 'clinic_id' => 50, 'is_system' => false]);
        DB::table('user_branch_roles')->insert(['membership_id' => $membership, 'role_id' => $role, 'assigned_by' => $this->actor->id]);
        $this->grant('exp_'.$user->id, ...$codes);

        return $user;
    }

    /** @param array<string,mixed> $overrides */
    private function expense(array $overrides = []): Expense
    {
        return Expense::factory()->create($overrides + ['clinic_id' => 50, 'branch_id' => $this->branch, 'category_id' => $this->category, 'created_by' => $this->actor->id]);
    }

    private function url(Expense $expense): string
    {
        return '/clinic/50/expenses/'.$expense->id.'/payments';
    }

    /** @param array<string,mixed> $overrides */
    private function account(string $code, array $overrides = []): int
    {
        $now = now()->utc()->format('Y-m-d H:i:s');

        return DB::table('financial_accounts')->insertGetId($overrides + [
            'clinic_id' => 50, 'legal_entity_id' => DB::table('clinic_branches')->where('id', $this->branch)->value('legal_entity_id'),
            'code' => $code, 'account_name' => 'Account '.$code, 'account_type' => 'cash', 'currency_code' => 'AFN',
            'account_identifier_encrypted' => Crypt::encryptString($code), 'created_by' => $this->actor->id, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function approved(string $amount): Expense
    {
        $expense = $this->expense(['amount' => $amount, 'currency_code' => 'AFN']);
        $this->post('/clinic/50/expenses/'.$expense->id.'/approve')->assertSessionHasNoErrors();

        return $expense->refresh();
    }

    /**
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    private function input(string $amount, array $overrides = []): array
    {
        return $overrides + ['financial_account_id' => $this->account, 'amount' => $amount, 'paid_on' => '2026-01-10',
            'idempotency_key' => bin2hex(random_bytes(8))];
    }

    private function payment(string $amount): ExpensePayment
    {
        $this->post($this->url, $this->input($amount))->assertSessionHasNoErrors();

        return ExpensePayment::query()->orderByDesc('id')->firstOrFail();
    }

    private function balance(): float
    {
        return (float) DB::table('account_balances')->where('financial_account_id', $this->account)->value('balance');
    }

    private function expenseStatus(): string
    {
        return $this->expense->refresh()->status->value;
    }

    public function test_part_payments_post_and_reverse(): void
    {
        $first = $this->payment('40');
        $this->assertSame(['40.0000', 'pending', 'approved', 1000.0], [$first->amount, $first->status->value, $this->expenseStatus(), $this->balance()]);
        $this->put("$this->url/$first->id", ['financial_account_id' => $this->account, 'amount' => '30.005', 'paid_on' => '2026-01-11'])->assertSessionHasNoErrors();
        $this->assertSame('30.0100', $first->refresh()->amount);
        $this->post("$this->url/$first->id/post")->assertSessionHasNoErrors();
        $this->assertSame(['partly_paid', 969.99], [$this->expenseStatus(), $this->balance()]);
        $this->post($this->url, $this->input('70'))->assertSessionHasErrors('amount');
        $second = $this->payment('69.99');
        $this->post("$this->url/$second->id/post")->assertSessionHasNoErrors();
        $this->assertSame(['paid', 900.0], [$this->expenseStatus(), $this->balance()]);
        $this->post($this->url, $this->input('1'))->assertSessionHasErrors('payment');
    }

    public function test_reversal_returns_the_money_and_the_status(): void
    {
        DB::table('account_balances')->update(['balance' => '0']);
        DB::table('financial_accounts')->where('id', $this->account)->update(['allow_negative' => true]);
        $first = $this->payment('40');
        $second = $this->payment('60');
        foreach ([$first, $second] as $payment) {
            $this->post("$this->url/$payment->id/post")->assertSessionHasNoErrors();
        }
        $this->assertSame('-100.0000', app(AccountBalanceService::class)->rebuild(50, $this->account));
        $this->post("$this->url/$first->id/cancel", ['reason' => 'No'])->assertSessionHasErrors('payment');
        $this->post("$this->url/$first->id/reverse")->assertSessionHasErrors('reason');
        $this->post("$this->url/$first->id/reverse", ['reason' => 'Wrong account'])->assertSessionHasNoErrors();
        $this->assertSame(['partly_paid', -60.0], [$this->expenseStatus(), $this->balance()]);
        $this->post("$this->url/$second->id/reverse", ['reason' => 'Returned'])->assertSessionHasNoErrors();
        $this->assertSame(['approved', 0.0], [$this->expenseStatus(), $this->balance()]);
        $this->post("$this->url/$second->id/reverse", ['reason' => 'Again'])->assertSessionHasErrors('payment');
        $this->post("$this->url/$second->id/post")->assertSessionHasErrors('payment');
        foreach (['expense_payment_created', 'expense_payment_posted', 'expense_payment_reversed', 'expense_settlement_changed', 'expense_payment_reverse_refused'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.'.$action]);
        }
    }

    public function test_void_waits_until_no_payment_is_live(): void
    {
        $payment = $this->payment('40');
        $void = '/clinic/50/expenses/'.$this->expense->id.'/void';
        $this->post($void, ['reason' => 'Error'])->assertSessionHasErrors('expense');
        $this->post("$this->url/$payment->id/cancel", ['reason' => 'Error'])->assertSessionHasNoErrors();
        $this->post($void, ['reason' => 'Error'])->assertSessionHasNoErrors();
        $this->assertSame('void', $this->expenseStatus());
        $this->post($this->url, $this->input('1'))->assertSessionHasErrors('payment');
        $this->get($this->url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('payments.total', 1)->where('abilities.create', false));
    }

    public function test_repeats_balance_dates_and_accounts(): void
    {
        $input = $this->input('40');
        $this->post($this->url, $input)->assertSessionHasNoErrors();
        $this->post($this->url, $input)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('expense_payments', 1);
        $this->post($this->url, ['amount' => '41'] + $input)->assertSessionHasErrors('idempotency_key');
        $payment = ExpensePayment::query()->firstOrFail();

        DB::table('account_balances')->update(['balance' => '10']);
        $this->post("$this->url/$payment->id/post")->assertSessionHasErrors('payment');
        $this->assertSame(['pending', 'approved', 10.0], [$payment->refresh()->status->value, $this->expenseStatus(), $this->balance()]);

        $future = $this->input('1', ['paid_on' => now()->addWeek()->toDateString()]);
        $this->post($this->url, $future)->assertSessionHasNoErrors();
        $this->post("$this->url/".ExpensePayment::query()->max('id').'/post')->assertSessionHasErrors('payment');

        DB::table('currencies')->insertOrIgnore(['code' => 'USD', 'english_name' => 'US dollar', 'minor_units' => 2, 'is_active' => true]);
        $other = $this->branch(50, 'TWO');
        foreach ([['currency_code' => 'USD'], ['is_active' => false], ['branch_id' => $other]] as $index => $change) {
            $account = $this->account('BAD'.$index, $change);
            $this->post($this->url, $this->input('1', ['financial_account_id' => $account]))->assertSessionHasErrors('financial_account_id');
        }
        $own = $this->account('OWN', ['branch_id' => $this->branch]);
        $this->post($this->url, $this->input('1', ['financial_account_id' => $own]))->assertSessionHasNoErrors();
        foreach (['0', '-1', '0.001', 'abc'] as $amount) {
            $this->post($this->url, $this->input($amount))->assertSessionHasErrors('amount');
        }
        $this->post($this->url, $this->input('1', ['status' => 'posted']))->assertSessionHasErrors('status');
        $unapproved = $this->expense(['currency_code' => 'AFN']);
        $this->post($this->url($unapproved), $this->input('1'))->assertSessionHasErrors('payment');
    }

    public function test_database_guards(): void
    {
        $payment = $this->payment('40');
        $this->post("$this->url/$payment->id/post")->assertSessionHasNoErrors();
        $spare = $this->payment('10');
        $row = fn (): array => (array) DB::table('expense_payments')->where('id', $payment->id)->first();
        foreach ([
            fn () => DB::table('expense_payments')->where('id', $payment->id)->delete(),
            fn () => DB::table('expense_payments')->where('id', $payment->id)->update(['amount' => '1']),
            fn () => DB::table('expense_payments')->where('id', $payment->id)->update(['status' => 'pending']),
            fn () => DB::table('expense_payments')->insert(['id' => null, 'status' => 'posted', 'idempotency_key' => 'x'] + $row()),
            fn () => DB::statement('INSERT OR REPLACE INTO expense_payments SELECT * FROM expense_payments WHERE id = '.$payment->id),
            fn () => DB::table('expense_payments')->where('id', $spare->id)->update(['amount' => '61']),
            // The expense status must match what is posted.
            fn () => DB::table('expenses')->where('id', $this->expense->id)->update(['status' => 'paid']),
            fn () => DB::table('expenses')->where('id', $this->expense->id)->update(['status' => 'approved']),
            fn () => DB::table('expenses')->where('id', $this->expense->id)->update(['status' => 'void', 'approved_by' => null]),
            fn () => DB::table('expenses')->where('id', $this->expense->id)->update(['amount' => '40']),
        ] as $index => $write) {
            try {
                $write();
                if ($index === 5) {
                    // A pending row may hold more than is left; posting it is what the guard stops.
                    DB::table('expense_payments')->where('id', $spare->id)->update(['status' => 'posted']);
                }
                $this->fail('Write '.$index.' was accepted.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('partly_paid', $this->expenseStatus());
    }

    public function test_access_is_by_branch_clinic_and_permission(): void
    {
        $payment = $this->payment('40');
        $viewer = $this->branchUser($this->branch, 'clinic.expenses.view', 'clinic.expense_payments.view');
        $this->actingAs($viewer)->get($this->url)->assertOk();
        foreach (['post', 'cancel', 'reverse'] as $action) {
            $this->post("$this->url/$payment->id/$action", ['reason' => 'No'])->assertForbidden();
        }
        $this->post($this->url, $this->input('1'))->assertForbidden();
        $this->put("$this->url/$payment->id", ['financial_account_id' => $this->account, 'amount' => '1', 'paid_on' => '2026-01-10'])->assertForbidden();

        $elsewhere = $this->branchUser($this->branch(50, 'TWO'), ...self::CODES);
        $this->actingAs($elsewhere)->get($this->url)->assertNotFound();
        $this->post("$this->url/$payment->id/post")->assertNotFound();

        $without = $this->branchUser($this->branch, 'clinic.expense_payments.view', 'clinic.expense_payments.post');
        $this->actingAs($without)->get($this->url)->assertForbidden();

        $this->actingAs($this->actor);
        $second = $this->approved('50.0000');
        $this->post($this->url($second)."/$payment->id/post")->assertNotFound();
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $this->get('/clinic/51/expenses/'.$this->expense->id.'/payments')->assertForbidden();
        $this->assertSame('pending', $payment->refresh()->status->value);
    }

    public function test_listing_search_filters_and_the_expense_list_link(): void
    {
        $this->payment('40');
        foreach (['q=cash' => 1, 'q=nobody' => 0, 'status=posted' => 0, 'status=pending' => 1, 'sort=amount&dir=asc' => 1] as $query => $total) {
            $this->get("$this->url?$query")->assertInertia(fn (Assert $page) => $page->component('clinic/expenses/payments')
                ->where('payments.total', $total)->where('expense.unpaid', '100.0000'));
        }
        $this->get('/clinic/50/expenses')->assertInertia(fn (Assert $page) => $page->where('expenses.data.0.can_view_payments', true));
    }

    public function test_seeder_adds_one_pending_payment_per_approved_expense(): void
    {
        $this->seed(ExpensePaymentSeeder::class);
        $this->seed(ExpensePaymentSeeder::class);
        $this->assertDatabaseCount('expense_payments', 1);
        $this->assertDatabaseHas('expense_payments', ['status' => 'pending', 'expense_id' => $this->expense->id]);
    }
}
