<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\PayrollPayment;
use App\Models\Users\User;
use App\Policies\PayrollPaymentPolicy;
use App\Policies\PayrollPolicy;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Finance\PayrollPaymentSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class PayrollPaymentTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/payroll-payments';

    private User $actor;

    private int $entity;

    private int $account;

    private int $payroll;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->grant(...array_values(PayrollPaymentPolicy::ACTIONS), ...array_values(PayrollPolicy::ACTIONS));
        $this->actingAs($this->actor);
        $this->entity = (int) DB::table('clinic_legal_entities')->where('clinic_id', 50)->value('id');
        $this->account = $this->account('CASH');
        DB::table('account_balances')->insert(['clinic_id' => 50, 'financial_account_id' => $this->account, 'balance' => '50000', 'updated_at' => now()]);
        $this->payroll = $this->payroll('E-101');
    }

    private function grant(string ...$codes): void
    {
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach ($codes as $code) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
    }

    private function revoke(string $code): void
    {
        DB::table('role_permissions')->whereIn('permission_id', DB::table('permissions')->where('code', $code)->pluck('id'))->delete();
    }

    /** @param array<string, mixed> $overrides */
    private function account(string $code, array $overrides = []): int
    {
        $now = now()->utc()->format('Y-m-d H:i:s');

        return DB::table('financial_accounts')->insertGetId($overrides + [
            'clinic_id' => 50, 'legal_entity_id' => $this->entity, 'code' => $code, 'account_name' => 'Account '.$code, 'account_type' => 'cash',
            'currency_code' => 'AFN', 'account_identifier_encrypted' => Crypt::encryptString($code), 'created_by' => $this->actor->id,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** An approved payroll with a net of 12399.9950, moved there as the database allows. */
    private function payroll(string $number, int $clinic = 50): int
    {
        $department = DB::table('departments')->insertGetId(['clinic_id' => $clinic, 'name' => 'Dept '.$number]);
        $position = DB::table('positions')->insertGetId(['clinic_id' => $clinic, 'department_id' => $department, 'title' => 'Lead '.$number]);
        $employee = DB::table('employees')->insertGetId(['clinic_id' => $clinic, 'employee_no' => $number, 'first_name' => 'Test', 'last_name' => 'Person '.$number,
            'department_id' => $department, 'position_id' => $position, 'hire_date' => '2025-01-01', 'employment_type' => 'permanent', 'status' => 'active']);
        $entity = DB::table('clinic_legal_entities')->where('clinic_id', $clinic)->value('id');
        $period = DB::table('payroll_periods')->where('clinic_id', $clinic)->value('id');
        if ($period === null) {
            $period = DB::table('payroll_periods')->insertGetId(['clinic_id' => $clinic, 'legal_entity_id' => $entity, 'start_date' => '2026-01-01',
                'end_date' => '2026-01-28', 'payment_due_on' => '2026-01-28', 'status' => 'open']);
            DB::table('payroll_periods')->where('id', $period)->update(['status' => 'processing']);
        }
        $id = DB::table('payrolls')->insertGetId(['clinic_id' => $clinic, 'period_id' => $period, 'employee_id' => $employee, 'currency_code' => 'AFN',
            'gross_snapshot' => '12399.995', 'deduction_snapshot' => '0', 'net_snapshot' => '12399.995', 'prepared_by' => $this->actor->id]);
        DB::table('payrolls')->where('id', $id)->update(['status' => 'approved', 'approved_by' => $this->actor->id, 'approved_at' => now()]);

        return $id;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return $overrides + ['payroll_id' => $this->payroll, 'financial_account_id' => $this->account, 'paid_on' => '2026-01-28', 'idempotency_key' => 'key-1'];
    }

    private function pending(): string
    {
        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();

        return self::URL.'/'.PayrollPayment::query()->latest('id')->value('id');
    }

    private function balance(?int $account = null): float
    {
        return (float) DB::table('account_balances')->where('financial_account_id', $account ?? $this->account)->value('balance');
    }

    private function assertPayroll(string $status): void
    {
        $this->assertDatabaseHas('payrolls', ['id' => $this->payroll, 'status' => $status]);
    }

    public function test_create_copies_the_net_and_a_repeated_submit_creates_nothing(): void
    {
        $url = $this->pending();
        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();
        $this->assertDatabaseCount('payroll_payments', 1);
        $payment = PayrollPayment::query()->sole();
        $this->assertSame(['PP-000001', 'pending', 'AFN', null], [$payment->payment_no, $payment->status->value, $payment->currency_code, $payment->journal_entry_id]);
        $this->assertEquals(12399.995, (float) $payment->amount);
        $this->assertSame(50000.0, $this->balance());

        $this->post(self::URL, $this->input(['idempotency_key' => 'key-2']))->assertSessionHasErrors('payroll_id');
        $this->post(self::URL, $this->input(['paid_on' => '2026-01-27']))->assertSessionHasErrors('idempotency_key');
        $this->assertSame('2026-01-28', substr($payment->refresh()->paid_at, 0, 10));
        $this->post(self::URL, $this->input(['payroll_id' => $this->payroll('E-102')]))->assertSessionHasErrors('idempotency_key');

        $other = $this->account('SECOND');
        $this->put($url, ['financial_account_id' => $other, 'paid_on' => '2026-01-20'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('payroll_payments', ['id' => $payment->id, 'financial_account_id' => $other]);
        $logs = AuditLog::query()->where('entity_type', 'payroll_payment')->where('result', 'success')->get();
        $this->assertCount(2, $logs);
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->assertDatabaseMissing('audit_log_changes', ['new_value' => '12399.995']);
    }

    public function test_journal_review_ignores_cancellation_before_posting(): void
    {
        $url = $this->pending();
        $this->post($url.'/cancel', ['reason' => 'Wrong account'])->assertSessionHasNoErrors();
        $this->artisan('finance:review-journals 50')->expectsOutput('Review items: 0')->assertSuccessful();
    }

    public function test_journal_review_only_flags_completed_sources_and_never_posts(): void
    {
        $payment = $this->pending();
        $this->artisan('finance:review-journals 0')->assertExitCode(2);
        $this->artisan('finance:review-journals 50')->expectsOutput('Review items: 0')->assertSuccessful();
        $this->post($payment.'/post')->assertSessionHasNoErrors();
        $balance = $this->balance();
        $this->artisan('finance:review-journals 50 --ids')
            ->expectsOutput('payroll_payments #'.PayrollPayment::sole()->id.' posted (mapping review)')
            ->expectsOutput('payroll_payments (mapping review): 1')->assertFailed();
        $this->assertSame($balance, $this->balance());
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_installments_settle_once_and_reversing_an_earlier_payment_reopens_only_its_share(): void
    {
        $first = $this->input(['installment_amount' => '4000.50']);
        $this->post(self::URL, $first)->assertSessionHasNoErrors();
        $this->post(self::URL, $first)->assertSessionHasNoErrors();
        $this->post(self::URL, $this->input())->assertSessionHasErrors('idempotency_key');
        $this->post(self::URL, ['installment_amount' => '4001'] + $first)->assertSessionHasErrors('idempotency_key');
        $this->assertDatabaseCount('payroll_payments', 1);
        $url = self::URL.'/'.PayrollPayment::sole()->id;
        $this->post($url.'/post')->assertSessionHasNoErrors();
        $this->assertPayroll('approved');
        $this->assertSame(45999.5, $this->balance());
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('payable.0.remaining', '8399.495'));
        $second = $this->input(['idempotency_key' => 'key-2']);
        foreach (['0', '-1', '1e2', '1.00001', '8399.4951'] as $bad) {
            $this->post(self::URL, ['installment_amount' => $bad] + $second)->assertSessionHasErrors('installment_amount');
        }
        $this->post(self::URL, $second)->assertSessionHasNoErrors();
        $last = self::URL.'/'.PayrollPayment::latest('id')->firstOrFail()->id;
        $this->post($last.'/post')->assertSessionHasNoErrors();
        $this->assertPayroll('paid');
        $this->assertEqualsWithDelta(37600.005, $this->balance(), 0.00001);
        $reverse = ['reference' => 'R1', 'reason' => 'Returned'];
        $this->post($url.'/reverse', $reverse)->assertSessionHasNoErrors();
        $this->post($url.'/reverse', $reverse)->assertSessionHasErrors('payment');
        $this->assertPayroll('approved');
        $this->assertEqualsWithDelta(41600.505, $this->balance(), 0.00001);
        $this->post(self::URL, $first)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('payroll_payments', 2);
        $this->post(self::URL, $this->input(['idempotency_key' => 'key-3']))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('payroll_payments', ['status' => 'pending', 'amount' => '4000.5']);
    }

    public function test_values_are_validated(): void
    {
        $this->post(self::URL, [])->assertSessionHasErrors(['payroll_id', 'financial_account_id', 'paid_on', 'idempotency_key']);
        foreach ([['amount' => '1'], ['payment_no' => 'X'], ['status' => 'posted'], ['currency_code' => 'USD'], ['journal_entry_id' => 1], ['paid_on' => '2026-02-30']] as $bad) {
            $this->post(self::URL, $this->input($bad))->assertSessionHasErrors(array_key_first($bad));
        }
        $entity = DB::table('clinic_legal_entities')->insertGetId(['clinic_id' => 50, 'country_code' => 'AF', 'legal_name' => 'Second', 'registration_number' => 'SECOND',
            'registration_status' => 'registered', 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('currencies')->insertOrIgnore(['code' => 'USD', 'english_name' => 'Dollar', 'minor_units' => 2, 'is_active' => true]);
        foreach ([$this->account('ELSE', ['legal_entity_id' => $entity]), $this->account('USD', ['currency_code' => 'USD']),
            $this->account('OFF', ['is_active' => false])] as $account) {
            $this->post(self::URL, $this->input(['financial_account_id' => $account]))->assertSessionHasErrors('financial_account_id');
        }
        $this->assertDatabaseCount('payroll_payments', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.payroll_payment_create_refused', 'result' => 'failure']);
    }

    public function test_posting_and_reversing_move_the_balance_and_the_payroll_both_ways(): void
    {
        $url = $this->pending();
        $this->post("$url/reverse", ['reason' => 'x', 'reference' => 'y'])->assertSessionHasErrors('payment');
        $this->post("/clinic/50/payrolls/{$this->payroll}/reverse", ['reason' => 'x'])->assertSessionHasErrors('payroll');

        $this->post("$url/post")->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(37600.005, $this->balance(), 0.00001);
        $this->assertPayroll('paid');
        $this->assertEqualsWithDelta(37600.005, $this->balance(), 0.00001);
        foreach (['post', 'cancel'] as $move) {
            $this->post("$url/$move", ['reason' => 'x'])->assertSessionHasErrors('payment');
        }
        $this->put($url, ['financial_account_id' => $this->account, 'paid_on' => '2026-01-20'])->assertSessionHasErrors('payment');
        $this->post("/clinic/50/payrolls/{$this->payroll}/reverse", ['reason' => 'x', 'reference' => 'y'])->assertSessionHasErrors('payroll');
        $this->assertEqualsWithDelta(37600.005, $this->balance(), 0.00001);

        $this->post("$url/reverse", ['reason' => 'Bounced'])->assertSessionHasErrors('reference');
        $this->post("$url/reverse", ['reason' => 'Bounced', 'reference' => 'B-1'])->assertSessionHasNoErrors();
        $this->assertSame(50000.0, $this->balance());
        $this->assertPayroll('approved');
        $this->post("$url/post")->assertSessionHasErrors('payment');

        // A reversed payment makes room for a new one with the next number.
        $this->post(self::URL, $this->input(['idempotency_key' => 'key-2']))->assertSessionHasNoErrors();
        $this->assertSame(['PP-000001', 'PP-000002'], PayrollPayment::query()->orderBy('id')->pluck('payment_no')->all());
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'reason', 'new_value' => 'Bounced']);
    }

    public function test_cancel_future_dates_and_low_balances(): void
    {
        $poor = $this->account('POOR');
        $this->post(self::URL, $this->input(['financial_account_id' => $poor]))->assertSessionHasNoErrors();
        $url = self::URL.'/'.PayrollPayment::query()->value('id');
        $this->post("$url/post")->assertSessionHasErrors(['payment' => 'The account balance is too low for this payment.']);
        $this->assertPayroll('approved');
        $this->assertDatabaseHas('payroll_payments', ['status' => 'pending']);
        $this->assertDatabaseMissing('account_balances', ['financial_account_id' => $poor]);

        $this->put($url, ['financial_account_id' => $this->account, 'paid_on' => now()->addWeek()->toDateString()])->assertSessionHasNoErrors();
        $this->post("$url/post")->assertSessionHasErrors('payment');

        DB::table('financial_accounts')->where('id', $poor)->update(['allow_negative' => true]);
        $this->put($url, ['financial_account_id' => $poor, 'paid_on' => '2026-01-28'])->assertSessionHasNoErrors();
        $this->post("$url/post")->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(-12399.995, $this->balance($poor), 0.00001);
        $this->post("$url/reverse", ['reason' => 'x', 'reference' => 'y'])->assertSessionHasNoErrors();

        $this->post(self::URL, $this->input(['idempotency_key' => 'key-2']))->assertSessionHasNoErrors();
        $next = self::URL.'/'.PayrollPayment::query()->latest('id')->value('id');
        $this->post("$next/cancel")->assertSessionHasErrors('reason');
        $this->post("$next/cancel", ['reason' => 'Wrong account'])->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('payroll_payments', ['status' => 'pending']);
        $this->delete($next)->assertStatus(405);
    }

    public function test_permissions_default_to_deny_and_amounts_are_protected(): void
    {
        $url = $this->pending();
        $this->revoke('clinic.payrolls.view_sensitive');
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('abilities.create', false)->where('abilities.post', false)
            ->missing('payments.data.0.amount')->has('payable', 0));
        $this->post("$url/post")->assertForbidden();
        $this->put($url, ['financial_account_id' => $this->account, 'paid_on' => '2026-01-20'])->assertForbidden();
        $this->revoke('clinic.payroll_payments.view');
        $this->get(self::URL)->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('payments'));
        $this->post("$url/cancel", ['reason' => 'x'])->assertForbidden();
    }

    public function test_another_clinic_records_cannot_be_linked_read_or_changed(): void
    {
        $this->ensureClinic(51);
        $entity = DB::table('clinic_legal_entities')->insertGetId(['clinic_id' => 51, 'country_code' => 'AF', 'legal_name' => 'Foreign', 'registration_number' => 'F',
            'registration_status' => 'registered', 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now()]);
        $payroll = $this->payroll('F-1', 51);
        $account = $this->account('FOREIGN', ['clinic_id' => 51, 'legal_entity_id' => $entity]);
        $this->post(self::URL, $this->input(['payroll_id' => $payroll]))->assertSessionHasErrors('payroll_id');
        $this->post(self::URL, $this->input(['financial_account_id' => $account]))->assertSessionHasErrors('financial_account_id');
        $id = PayrollPayment::factory()->create(['clinic_id' => 51, 'payroll_id' => $payroll, 'financial_account_id' => $account, 'amount' => '12399.995'])->id;
        foreach (['post', 'cancel', 'reverse'] as $move) {
            $this->post(self::URL."/$id/$move", ['reason' => 'x', 'reference' => 'y'])->assertNotFound();
        }
        $this->get('/clinic/51/payroll-payments')->assertForbidden();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('payments.total', 0)->has('payable', 1)->has('accounts', 1));
    }

    public function test_list_search_and_filters(): void
    {
        $this->pending();
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->component('clinic/payroll-payments/index')->where('payments.total', 1)
            ->where('payments.data.0.paid_on', '2026-01-28'));
        foreach (['q=pp-000001' => 1, 'q=e-101' => 1, 'q=nobody' => 0, 'status=posted' => 0, 'account=999' => 0, 'period=999' => 0, 'sort=payment_no&dir=asc' => 1] as $query => $total) {
            $this->get(self::URL.'?'.$query)->assertInertia(fn (Assert $page) => $page->where('payments.total', $total));
        }
    }

    public function test_database_guards_reject_invalid_rows(): void
    {
        $columns = array_column(DB::select('PRAGMA table_info(payroll_payments)'), 'name');
        $this->assertSame(['id', 'clinic_id', 'payroll_id', 'financial_account_id', 'payment_no', 'amount', 'currency_code', 'status', 'paid_at',
            'journal_entry_id', 'idempotency_key', 'amount_specified'], $columns);
        $this->pending();
        $row = (array) DB::table('payroll_payments')->first();
        $id = $row['id'];
        unset($row['id']);
        $second = ['payroll_id' => $this->payroll('E-102'), 'payment_no' => 'PP-000002', 'idempotency_key' => 'two'] + $row;
        $table = fn () => DB::table('payroll_payments')->where('id', $id);
        $rejected = function (callable ...$writes): void {
            foreach ($writes as $write) {
                try {
                    $write();
                    $this->fail('The database accepted an invalid payment write.');
                } catch (QueryException) {
                    $this->assertDatabaseCount('payroll_payments', 1);
                }
            }
        };
        $rejected(
            fn () => DB::table('payroll_payments')->insert(['payment_no' => 'PP-000001'] + $second),
            fn () => DB::table('payroll_payments')->insert(['idempotency_key' => 'key-1'] + $second),
            fn () => DB::table('payroll_payments')->insert(['payroll_id' => $this->payroll] + $second),
            fn () => DB::table('payroll_payments')->insert(['amount' => '12400'] + $second),
            fn () => DB::table('payroll_payments')->insert(['status' => 'posted'] + $second),
            fn () => $table()->update(['amount' => '1']),
            fn () => $table()->delete(),
            fn () => DB::table('payrolls')->where('id', $this->payroll)->update(['status' => 'reversed']),
        );
        $this->assertSame(1, $table()->update(['status' => 'posted']));
        $rejected(fn () => $table()->update(['status' => 'pending']), fn () => $table()->update(['paid_at' => '2026-02-01']));
        DB::table('payrolls')->where('id', $this->payroll)->update(['status' => 'paid']);
        $rejected(fn () => DB::table('payrolls')->where('id', $this->payroll)->update(['status' => 'approved']));
        $this->assertSame(1, $table()->update(['status' => 'reversed']));
        $rejected(fn () => $table()->update(['status' => 'posted']));
        $this->assertSame(1, DB::table('payrolls')->where('id', $this->payroll)->update(['status' => 'approved']));
    }

    public function test_demo_seeder_is_idempotent(): void
    {
        $this->seed(PayrollPaymentSeeder::class);
        $this->seed(PayrollPaymentSeeder::class);
        $this->assertDatabaseCount('payroll_payments', 1);
    }
}
