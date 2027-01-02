<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\DocumentNumberingPolicies\DocumentNumberingPolicy;
use App\Models\Finance\FinancialAccount;
use App\Models\Finance\Invoice;
use App\Models\Finance\PatientCreditNote;
use App\Models\Finance\PatientPayment;
use App\Models\Finance\PatientRefund;
use App\Models\Finance\PaymentMethod;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Finance\AccountBalanceService;
use Database\Seeders\Finance\DemoPatientRefundSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class PatientRefundTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const BILLING = [Permission::VIEW_INVOICES, Permission::CREATE_INVOICES, Permission::ISSUE_INVOICES, Permission::VIEW_INVOICE_ITEMS,
        Permission::CREATE_INVOICE_ITEMS, Permission::VIEW_PAYMENT_ALLOCATIONS, Permission::CREATE_PAYMENT_ALLOCATIONS,
        Permission::UPDATE_PAYMENT_ALLOCATIONS, Permission::VIEW_PATIENT_PAYMENTS, Permission::CREATE_PATIENT_PAYMENTS,
        Permission::POST_PATIENT_PAYMENTS, Permission::REVERSE_PATIENT_PAYMENTS, Permission::VIEW_PATIENT_CREDIT_NOTES,
        Permission::CREATE_PATIENT_CREDIT_NOTES, Permission::APPROVE_PATIENT_CREDIT_NOTES];

    private const REFUNDS = [Permission::VIEW_PATIENT_REFUNDS, Permission::CREATE_PATIENT_REFUNDS, Permission::UPDATE_PATIENT_REFUNDS,
        Permission::APPROVE_PATIENT_REFUNDS, Permission::PAY_PATIENT_REFUNDS];

    private int $keys = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 04:00:00');
        foreach (['AFN' => 2, 'JPY' => 0, 'KWD' => 3] as $code => $minor) {
            DB::table('currencies')->updateOrInsert(['code' => $code], ['english_name' => $code, 'minor_units' => $minor, 'is_active' => true]);
        }
        DB::table('countries')->insertOrIgnore(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
        DB::table('locales')->insertOrIgnore(['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true]);
    }

    public function test_prior_returns_cap_a_second_refund_without_another_cash_movement(): void
    {
        $f = $this->office(61);
        [$maker, $approver] = [$this->staff($f), $this->staff($f)];
        $payment = $this->payment($f, $maker, '1200');
        $this->send($maker, 'post', $this->url($f), $this->data($payment, '800'))->assertStatus(303);
        $refund = PatientRefund::sole();
        $url = $this->url($f, "/{$refund->id}");
        $this->send($approver, 'patch', $url.'/approve')->assertStatus(303);
        $this->send($approver, 'patch', $url.'/pay')->assertStatus(303);
        $this->assertSame('400.0000', $this->balance($payment));
        $this->send($maker, 'post', $this->url($f), $this->data($payment, '401'))->assertUnprocessable();
        $this->assertSame('400.0000', $this->balance($payment));
        $this->assertDatabaseCount('patient_refunds', 1);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('doctor_commission_entries', 0);
        $this->send($maker, 'post', $this->url($f), $this->data($payment, '400'))->assertStatus(303);
    }

    public function test_request_edit_approve_and_pay_are_audited_and_lower_the_balance(): void
    {
        $f = $this->office(61);
        [$maker, $approver] = [$this->staff($f), $this->staff($f)];
        $payment = $this->payment($f, $maker, '200');
        $data = $this->data($payment, '30', ['reason' => 'SECRETREASON']);

        $this->send($maker, 'post', $this->url($f), $data)->assertStatus(303);
        $this->send($maker, 'post', $this->url($f), $data)->assertStatus(303);
        $this->send($maker, 'post', $this->url($f), ['amount' => '31'] + $data)->assertJsonValidationErrors('idempotency_key');
        $refund = PatientRefund::query()->sole();
        $this->assertSame(['RF-00001', 'requested', '30.0000', 'AFN', $maker->id], [$refund->refund_no, $refund->status->value, $refund->amount, $refund->currency_code, $refund->requested_by]);
        $this->assertArrayNotHasKey('reason', $refund->toArray());
        $url = $this->url($f, "/{$refund->id}");
        $edit = ['financial_account_id' => $payment->financial_account_id, 'amount' => '40.5', 'reason' => 'SECRETREASON'];
        $this->send($maker, 'put', $url, $edit)->assertStatus(303);
        $this->send($maker, 'put', $url, $edit)->assertStatus(303);
        $this->send($approver, 'patch', $url.'/approve')->assertStatus(303);
        $this->assertSame('200.0000', $this->balance($payment));
        $this->send($approver, 'patch', $url.'/pay')->assertStatus(303);
        $this->send($approver, 'patch', $url.'/pay')->assertStatus(303);

        $refund->refresh();
        $this->assertSame(['paid', $approver->id, $approver->id], [$refund->status->value, $refund->approved_by, $refund->paid_by]);
        $this->assertNotNull($refund->refunded_at);
        $this->assertSame('159.5000', $this->balance($payment));
        $this->assertSame('159.5000', app(AccountBalanceService::class)->rebuild(61, $payment->financial_account_id));
        foreach (['requested', 'updated', 'approved', 'paid'] as $event) {
            $log = AuditLog::where('action', 'patient_refund.'.$event)->sole();
            $this->assertTrue(app(AuditTrail::class)->verify($log), $event);
        }
        $dump = (string) json_encode(DB::table('audit_log_changes')->whereIn('audit_log_id', AuditLog::where('entity_type', 'patient_refund')->pluck('id'))
            ->where('field', '<>', 'refund_no')->get(['field', 'old_value', 'new_value']));
        foreach (['SECRETREASON', '40.5', '30.0'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $dump);
        }
    }

    public function test_refunded_money_cannot_be_allocated_or_its_payment_reversed(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $invoice = $this->issued($f, $user, '100');
        $payment = $this->payment($f, $user, '100');
        $this->send($user, 'post', $this->url($f), $this->data($payment, '80'))->assertStatus(303);
        $this->send($user, 'post', $this->url($f), $this->data($payment, '20.01'))->assertJsonValidationErrors('amount');

        $allocations = "/clinics/61/branches/{$f['branch']}/payment-allocations";
        $this->send($user, 'post', $allocations, ['payment_id' => $payment->id, 'invoice_id' => $invoice, 'applied_amount' => '20.01'])->assertJsonValidationErrors('applied_amount');
        $row = ['clinic_id' => 61, 'payment_id' => $payment->id, 'invoice_id' => $invoice, 'currency_code' => 'AFN', 'applied_at' => now()->toIso8601String()];
        $this->assertDatabaseRefuses(fn () => DB::table('payment_allocations')->insert($row + ['applied_amount' => 21]));
        $reverse = "/clinics/61/branches/{$f['branch']}/patient-payments/{$payment->id}/reverse";
        $this->send($user, 'patch', $reverse, ['reversal_reason' => 'Wrong'])->assertJsonValidationErrors('payment');
        $this->assertDatabaseRefuses(fn () => DB::table('patient_payments')->where('id', $payment->id)->update(['status' => 'reversed', 'reversed_at' => now(), 'reversal_reason' => 'x']));

        $this->send($user, 'post', $allocations, ['payment_id' => $payment->id, 'invoice_id' => $invoice, 'applied_amount' => '20'])->assertStatus(303);
        $this->assertDatabaseRefuses(fn () => DB::table('payment_allocations')->update(['applied_amount' => 21]));
        // A rejected refund frees its money again.
        $this->send($user, 'patch', $this->url($f, '/'.PatientRefund::query()->value('id').'/reject'))->assertStatus(303);
        $this->send($user, 'put', "$allocations/".DB::table('payment_allocations')->value('id'), ['applied_amount' => '100', 'reason' => 'All'])->assertStatus(303);
        $this->assertSame('paid', Invoice::findOrFail($invoice)->status->value);
    }

    public function test_money_on_a_credited_invoice_is_refunded_up_to_the_excess(): void
    {
        $f = $this->office(61);
        [$maker, $approver] = [$this->staff($f), $this->staff($f)];
        $invoice = $this->issued($f, $maker, '100');
        [$first, $second] = [$this->payment($f, $maker, '70'), $this->payment($f, $maker, '30')];
        $allocations = "/clinics/61/branches/{$f['branch']}/payment-allocations";
        foreach ([[$first, '70'], [$second, '30']] as [$payment, $amount]) {
            $this->send($maker, 'post', $allocations, ['payment_id' => $payment->id, 'invoice_id' => $invoice, 'applied_amount' => $amount])->assertStatus(303);
        }
        $with = ['invoice_id' => $invoice];
        $this->send($maker, 'post', $this->url($f), $this->data($first, '1', $with))->assertJsonValidationErrors('amount');
        $this->send($maker, 'post', $this->url($f), $this->data($first, '1'))->assertJsonValidationErrors('amount');

        $this->credit($f, $maker, $approver, $invoice, '50');
        // More than this payment put there, then more than the excess left after it.
        $this->send($maker, 'post', $this->url($f), $this->data($second, '30.01', $with))->assertJsonValidationErrors('amount');
        $this->send($maker, 'post', $this->url($f), $this->data($first, '40', $with))->assertStatus(303);
        $this->send($maker, 'post', $this->url($f), $this->data($second, '10.01', $with))->assertJsonValidationErrors('amount');
        $this->send($maker, 'post', $this->url($f), $this->data($second, '10', $with))->assertStatus(303);

        $row = DB::table('payment_allocations')->where('payment_id', $second->id)->value('id');
        $this->send($maker, 'put', "$allocations/$row", ['applied_amount' => '29', 'reason' => 'Lower'])->assertJsonValidationErrors('applied_amount');
        $this->assertDatabaseRefuses(fn () => DB::table('payment_allocations')->where('id', $row)->update(['applied_amount' => 29]));
        $copy = (array) DB::table('patient_refunds')->where('payment_id', $second->id)->first();
        $this->assertDatabaseRefuses(fn () => DB::table('patient_refunds')->insert(['id' => null, 'amount' => 1, 'refund_no' => 'X-1', 'idempotency_key' => 'x1'] + $copy));

        // A fully credited invoice still pays back the rest.
        $this->credit($f, $maker, $approver, $invoice, '50');
        $this->assertSame('credited', Invoice::findOrFail($invoice)->status->value);
        $this->send($maker, 'post', $this->url($f), $this->data($first, '30', $with))->assertStatus(303);
        $this->send($maker, 'post', $this->url($f), $this->data($second, '20', $with))->assertStatus(303);
        $url = $this->url($f, '/'.PatientRefund::query()->min('id'));
        $this->send($approver, 'patch', $url.'/approve')->assertStatus(303);
        $this->send($approver, 'patch', $url.'/pay')->assertStatus(303);
        $this->assertSame('60.0000', $this->balance($first));
        $this->assertSame('credited', Invoice::findOrFail($invoice)->status->value);
    }

    public function test_invalid_moves_are_refused_by_the_service_and_the_database(): void
    {
        $f = $this->office(61);
        [$maker, $approver] = [$this->staff($f), $this->staff($f)];
        $payment = $this->payment($f, $maker, '100');
        $this->send($approver, 'post', $this->url($f), $this->data($payment, '10'))->assertStatus(303);
        $url = $this->url($f, '/'.PatientRefund::query()->value('id'));
        $stamp = '2026-12-20 04:00:00';

        $this->send($maker, 'patch', $url.'/pay')->assertJsonValidationErrors('refund');
        $this->send($approver, 'patch', $url.'/approve')->assertJsonValidationErrors('refund');
        $this->assertDatabaseRefuses(fn () => DB::table('patient_refunds')->update(['status' => 'approved', 'approved_by' => $approver->id, 'approved_at' => $stamp]));
        $this->assertDatabaseRefuses(fn () => DB::table('patient_refunds')->update(['status' => 'paid', 'paid_by' => $maker->id, 'refunded_at' => $stamp]));
        $this->assertDatabaseRefuses(fn () => DB::table('patient_refunds')->update(['amount' => 101]));
        $this->assertDatabaseRefuses(fn () => DB::table('patient_refunds')->update(['amount' => 1.005]));

        $this->send($maker, 'patch', $url.'/approve')->assertStatus(303);
        $this->send($maker, 'patch', $url.'/approve')->assertJsonValidationErrors('refund');
        $this->send($maker, 'put', $url, ['financial_account_id' => $payment->financial_account_id, 'amount' => '1', 'reason' => 'x'])->assertJsonValidationErrors('refund');
        $this->assertDatabaseRefuses(fn () => DB::table('patient_refunds')->update(['amount' => 1]));
        $this->assertDatabaseRefuses(fn () => DB::table('patient_refunds')->delete());

        $this->send($maker, 'patch', $url.'/pay')->assertStatus(303);
        foreach (['approve', 'reject'] as $action) {
            $this->send($maker, 'patch', $url.'/'.$action)->assertJsonValidationErrors('refund');
        }
        $this->assertDatabaseRefuses(fn () => DB::table('patient_refunds')->update(['status' => 'rejected', 'rejected_by' => $maker->id, 'rejected_at' => $stamp]));
    }

    public function test_amounts_follow_the_currency_and_bad_input_is_refused(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        foreach ([['AFN', '1.005', '1.01'], ['JPY', '1.5', '2'], ['KWD', '1.0005', '1.125']] as [$currency, $bad, $good]) {
            $payment = $this->payment($f, $user, '100', $currency);
            $this->send($user, 'post', $this->url($f), $this->data($payment, $bad))->assertJsonValidationErrors('amount');
            $this->send($user, 'post', $this->url($f), $this->data($payment, $good))->assertStatus(303);
        }
        $afn = PatientPayment::query()->where('currency_code', 'AFN')->firstOrFail();
        foreach (['0', '-1', '1e2', '101', ''] as $value) {
            $this->send($user, 'post', $this->url($f), $this->data($afn, $value))->assertJsonValidationErrors('amount');
        }
        $this->send($user, 'post', $this->url($f), $this->data($afn, '1', ['reason' => '   ']))->assertJsonValidationErrors('reason');
        $this->send($user, 'post', $this->url($f), $this->data($afn, '1', ['status' => 'paid']))->assertJsonValidationErrors('request');
        $kwd = PatientPayment::query()->where('currency_code', 'KWD')->value('financial_account_id');
        $this->send($user, 'post', $this->url($f), $this->data($afn, '1', ['financial_account_id' => $kwd]))->assertJsonValidationErrors('financial_account_id');
        $this->send($user, 'post', $this->url($f), $this->data($afn, '1', ['invoice_id' => 999]))->assertJsonValidationErrors('invoice_id');

        DB::table('document_numbering_policies')->where('document_type', 'refund')->update(['is_active' => 0]);
        $this->send($user, 'post', $this->url($f), $this->data($afn, '1'))->assertJsonValidationErrors('refund');
        $this->assertSame(3, PatientRefund::query()->count());
    }

    public function test_other_clinics_branches_and_missing_permissions_are_refused(): void
    {
        $f = $this->office(61);
        $other = $this->office(62);
        $user = $this->staff($f);
        $stranger = $this->staff($other);
        $payment = $this->payment($f, $user, '100');
        $foreign = $this->payment($other, $stranger, '100');
        $this->send($user, 'post', $this->url($f), $this->data($payment, '10'))->assertStatus(303);
        $id = (int) PatientRefund::query()->value('id');
        $edit = ['financial_account_id' => $foreign->financial_account_id, 'amount' => '1', 'reason' => 'x'];

        $this->send($user, 'post', $this->url($f), $this->data($foreign, '1'))->assertNotFound();
        $this->send($user, 'post', $this->url($f), $this->data($payment, '1', ['financial_account_id' => $foreign->financial_account_id]))->assertJsonValidationErrors('financial_account_id');
        $this->send($user, 'put', $this->url($f, "/{$id}"), $edit)->assertJsonValidationErrors('financial_account_id');
        $this->send($stranger, 'get', $this->url($f))->assertForbidden();
        $this->send($stranger, 'get', $this->url($other))->assertOk()->assertJsonPath('total', 0);
        $this->send($stranger, 'post', $this->url($other), $this->data($payment, '1'))->assertNotFound();
        $this->send($stranger, 'put', $this->url($other, "/{$id}"), $edit)->assertNotFound();
        foreach (['approve', 'reject', 'pay'] as $action) {
            $this->send($stranger, 'patch', $this->url($other, "/{$id}/{$action}"))->assertNotFound();
            $this->send($stranger, 'patch', $this->url($f, "/{$id}/{$action}"))->assertForbidden();
        }

        $viewer = $this->staff($f, [Permission::VIEW_PATIENT_REFUNDS]);
        $this->send($viewer, 'get', $this->url($f))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('total', 1);
        $this->send($viewer, 'post', $this->url($f), $this->data($payment, '1'))->assertForbidden();
        foreach (['approve', 'reject', 'pay'] as $action) {
            $this->send($viewer, 'patch', $this->url($f, "/{$id}/{$action}"))->assertForbidden();
        }
        // The update permission rejects only one's own request, and nothing approved.
        $clerk = $this->staff($f, [Permission::VIEW_PATIENT_REFUNDS, Permission::CREATE_PATIENT_REFUNDS, Permission::UPDATE_PATIENT_REFUNDS]);
        $this->send($clerk, 'patch', $this->url($f, "/{$id}/reject"))->assertForbidden();
        $this->send($clerk, 'post', $this->url($f), $this->data($payment, '1'))->assertStatus(303);
        $own = (int) PatientRefund::query()->max('id');
        $this->send($clerk, 'patch', $this->url($f, "/{$own}/reject"))->assertStatus(303);
        $this->send($this->staff($f), 'patch', $this->url($f, "/{$id}/approve"))->assertStatus(303);
        $this->send($clerk, 'patch', $this->url($f, "/{$id}/reject"))->assertForbidden();
        $this->send($clerk, 'patch', $this->url($f, "/{$id}/pay"))->assertForbidden();
        $this->send($this->staff($f, []), 'get', $this->url($f))->assertForbidden();
        $this->assertSame('approved', PatientRefund::findOrFail($id)->status->value);
    }

    public function test_the_page_lists_searches_filters_and_offers_the_payment(): void
    {
        $f = $this->office(61);
        $user = $this->staff($f);
        $payment = $this->payment($f, $user, '100');
        foreach (['10', '20'] as $amount) {
            $this->send($user, 'post', $this->url($f), $this->data($payment, $amount, ['reason' => 'Why '.$amount]))->assertStatus(303);
        }

        $this->actingAs($user)->withoutVite()->get($this->url($f)."?receipt={$payment->receipt_no}&sort=amount&dir=asc")
            ->assertInertia(fn (AssertableInertia $page) => $page->component('clinic/patient-refunds/index')
                ->has('refunds.data', 2)->where('refunds.data.0.amount', '10.0000')->where('refunds.data.0.reason', 'Why 10')
                ->where('payment.id', $payment->id)->where('payment.free', '70.0000')->has('accounts', 1)->where('can.pay', true)
                ->where('patientRefundsUrl', $this->url($f)));
        foreach (['q=RF-00002' => 1, 'q=PT-000001' => 2, 'status=paid' => 0, 'currency=afn' => 2, 'from=2026-12-21' => 0, 'to=2026-12-20' => 2] as $query => $total) {
            $this->send($user, 'get', $this->url($f).'?'.$query)->assertJsonPath('total', $total);
        }
        $this->send($user, 'get', $this->url($f).'?sort=reason')->assertJsonValidationErrors('sort');
    }

    public function test_a_low_balance_and_a_failed_audit_leave_everything_unchanged(): void
    {
        $f = $this->office(61);
        [$maker, $approver] = [$this->staff($f), $this->staff($f)];
        $payment = $this->payment($f, $maker, '100');
        $this->send($maker, 'post', $this->url($f), $this->data($payment, '60'))->assertStatus(303);
        $url = $this->url($f, '/'.PatientRefund::query()->value('id'));
        $this->send($approver, 'patch', $url.'/approve')->assertStatus(303);

        DB::table('account_balances')->update(['balance' => 50]);
        $this->send($approver, 'patch', $url.'/pay')->assertJsonValidationErrors('payment');
        DB::table('account_balances')->update(['balance' => 100]);
        DB::unprepared("CREATE TRIGGER fail_refund_audit BEFORE INSERT ON audit_logs WHEN NEW.action = 'patient_refund.paid' BEGIN SELECT RAISE(ABORT, 'Audit unavailable'); END");
        $this->send($approver, 'patch', $url.'/pay')->assertServerError();
        $this->assertSame('approved', PatientRefund::query()->sole()->status->value);
        $this->assertSame('100.0000', $this->balance($payment));
    }

    public function test_the_demo_seeder_adds_one_request_only_where_a_demo_payment_is_posted(): void
    {
        $f = $this->office(61);
        DB::table('clinics')->where('id', 61)->update(['code' => 'DEMO-KABUL']);
        $user = $this->staff($f);

        $this->seed(DemoPatientRefundSeeder::class);
        $this->assertSame(0, PatientRefund::query()->count());

        $this->payment($f, $user, '100');
        $this->seed(DemoPatientRefundSeeder::class);
        $this->seed(DemoPatientRefundSeeder::class);
        $this->assertSame('requested', PatientRefund::query()->sole()->status->value);
    }

    /** @return array<string, int> */
    private function office(int $clinic): array
    {
        $f = $this->fixture($clinic, true);
        $f['entity'] = DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => 'Operator '.$clinic, 'registration_status' => 'registered',
            'registration_number' => 'R-'.$clinic, 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('clinic_branches')->where('id', $f['branch'])->update([
            'legal_entity_id' => $f['entity'], 'currency_code' => 'AFN', 'default_locale_code' => 'en', 'time_zone' => 'Asia/Kabul',
        ]);
        $plain = ['include_year' => false, 'number_width' => 5, 'reset_period' => 'never'];
        foreach (['invoice' => ['prefix' => 'INV'], 'receipt' => ['prefix' => 'RC'] + $plain, 'credit_note' => ['prefix' => 'CN'] + $plain,
            'refund' => ['prefix' => 'RF'] + $plain] as $type => $values) {
            $policy = DocumentNumberingPolicy::factory()->forClinic($clinic, $f['branch'])->state(['document_type' => $type] + $values)->create();
            DB::table('document_numbering_policies')->where('id', $policy->id)->update(['is_active' => 1]);
        }

        return $f;
    }

    /**
     * @param  array<string, int>  $f
     * @param  list<string>|null  $refunds  The refund permissions, on top of billing; null gives all of them.
     */
    private function staff(array $f, ?array $refunds = null): User
    {
        $user = User::factory()->create(['scope' => 'clinic']);
        $member = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'user_id' => $user->id,
            'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 'rf_'.$user->id, 'name' => 'Refunds '.$user->id, 'scope' => 'clinic', 'clinic_id' => $f['clinic'], 'is_system' => false]);
        foreach ([...self::BILLING, ...$refunds ?? self::REFUNDS] as $code) {
            $permission = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => $f['user']]);

        return $user;
    }

    /** A posted payment, received and posted through the app so the account balance is real. @param array<string, int> $f */
    private function payment(array $f, User $user, string $amount, string $currency = 'AFN'): PatientPayment
    {
        $account = FinancialAccount::query()->where('clinic_id', $f['clinic'])->where('currency_code', $currency)->value('id')
            ?? FinancialAccount::factory()->create(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'currency_code' => $currency,
                'legal_entity_id' => $f['entity'], 'created_by' => $f['user'], 'is_default' => false])->id;
        $base = "/clinics/{$f['clinic']}/branches/{$f['branch']}/patient-payments";
        $this->send($user, 'post', $base, ['patient_id' => $f['patient'], 'financial_account_id' => $account, 'amount' => $amount,
            'payment_method' => PaymentMethod::factory()->create()->code, 'idempotency_key' => 'pay-'.++$this->keys])->assertStatus(303);
        $id = (int) PatientPayment::query()->max('id');
        $this->send($user, 'post', "{$base}/{$id}/post")->assertStatus(303);

        return PatientPayment::findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function data(PatientPayment $payment, string $amount, array $extra = []): array
    {
        return $extra + ['payment_id' => $payment->id, 'financial_account_id' => $payment->financial_account_id,
            'amount' => $amount, 'reason' => 'Overpayment', 'idempotency_key' => 'refund-'.++$this->keys];
    }

    private function balance(PatientPayment $payment): string
    {
        return number_format((float) DB::table('account_balances')->where('financial_account_id', $payment->financial_account_id)->value('balance'), 4, '.', '');
    }

    /** @param array<string, int> $f */
    private function issued(array $f, User $user, string $price): int
    {
        $base = "/clinics/{$f['clinic']}/branches/{$f['branch']}/invoices";
        $this->send($user, 'post', $base, ['patient_id' => $f['patient'], 'currency_code' => 'AFN'])->assertStatus(303);
        $id = (int) Invoice::query()->max('id');
        $this->send($user, 'post', "{$base}/{$id}/items", ['description_snapshot' => 'Cleaning', 'quantity' => '1', 'unit_price_snapshot' => $price])->assertStatus(303);
        $this->send($user, 'post', "{$base}/{$id}/issue")->assertStatus(303);

        return $id;
    }

    /** @param array<string, int> $f */
    private function credit(array $f, User $maker, User $approver, int $invoice, string $amount): void
    {
        $base = "/clinics/{$f['clinic']}/branches/{$f['branch']}/patient-credit-notes";
        $this->send($maker, 'post', $base, ['invoice_id' => $invoice, 'amount' => $amount])->assertStatus(303);
        $url = $base.'/'.PatientCreditNote::query()->max('id');
        $this->send($approver, 'patch', $url.'/approve')->assertStatus(303);
        $this->send($approver, 'patch', $url.'/post')->assertStatus(303);
    }

    /** @param array<string, int> $f */
    private function url(array $f, string $tail = ''): string
    {
        return "/clinics/{$f['clinic']}/branches/{$f['branch']}/patient-refunds".$tail;
    }

    /** @param array<string, mixed> $data */
    private function send(User $user, string $method, string $url, array $data = []): TestResponse
    {
        return $this->actingAs($user)->json(strtoupper($method), $url, $data);
    }

    private function assertDatabaseRefuses(callable $write): void
    {
        try {
            $write();
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('The database accepted a write it must refuse.');
    }
}
