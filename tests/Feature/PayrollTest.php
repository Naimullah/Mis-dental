<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\Payroll;
use App\Models\Users\User;
use App\Policies\PayrollItemPolicy;
use App\Policies\PayrollPaymentPolicy;
use App\Policies\PayrollPolicy;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Finance\PayrollSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class PayrollTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/payrolls';

    private User $actor;

    private int $employee;

    private int $period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->grant(...array_values(PayrollPolicy::ACTIONS), ...array_values(PayrollItemPolicy::ACTIONS));
        $this->grant('clinic.payroll_periods.view', 'clinic.payroll_periods.create', 'clinic.payroll_periods.update');
        $this->actingAs($this->actor);
        $this->employee = $this->employee(50, 'E-101');
        $this->period = $this->period(50);
    }

    private function grant(string ...$codes): void
    {
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach ($codes as $code) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
    }

    private function revoke(string $key): void
    {
        DB::table('role_permissions')->whereIn('permission_id',
            DB::table('permissions')->where('code', PayrollPolicy::ACTIONS[$key])->pluck('id'))->delete();
    }

    /** An active employee assigned to the clinic's legal entity, with an approved salary. */
    private function employee(int $clinic, string $number, array $salary = [], string $status = 'active', bool $assigned = true): int
    {
        $this->ensureClinic($clinic);
        $department = DB::table('departments')->insertGetId(['clinic_id' => $clinic, 'name' => 'Dept '.$number]);
        $position = DB::table('positions')->insertGetId(['clinic_id' => $clinic, 'department_id' => $department, 'title' => 'Lead '.$number]);
        $id = DB::table('employees')->insertGetId([
            'clinic_id' => $clinic, 'employee_no' => $number, 'first_name' => 'Test', 'last_name' => 'Person '.$number,
            'department_id' => $department, 'position_id' => $position, 'hire_date' => '2025-01-01',
            'employment_type' => 'permanent', 'status' => $status,
        ]);
        if ($assigned) {
            if (! DB::table('clinic_branches')->where('clinic_id', $clinic)->exists()) {
                $this->branch($clinic);
            }
            DB::table('clinic_branches')->where('clinic_id', $clinic)->whereNull('legal_entity_id')
                ->update(['legal_entity_id' => DB::table('clinic_legal_entities')->where('clinic_id', $clinic)->value('id')]);
            $branch = DB::table('clinic_branches')->where('clinic_id', $clinic)->value('id');
            DB::table('employee_branch_assignments')->insert(['clinic_id' => $clinic, 'employee_id' => $id, 'branch_id' => $branch,
                'position_id' => $position, 'starts_on' => '2025-01-01', 'is_primary' => true, 'status' => 'active']);
        }
        DB::table('employee_salary_structures')->insert($salary + [
            'clinic_id' => $clinic, 'employee_id' => $id, 'base_salary' => '12345.6750', 'fixed_allowance' => '100.0000',
            'currency_code' => 'AFN', 'effective_from' => '2025-01-01', 'approved_by' => $this->actor->id,
        ]);

        return $id;
    }

    private function branch(int $clinic): void
    {
        $entity = DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => 'Other Ltd', 'registration_number' => 'OTHER-'.$clinic,
            'registration_status' => 'registered', 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('clinic_branches')->insert([
            'clinic_id' => $clinic, 'code' => 'MAIN', 'name' => 'Main', 'status' => 'active', 'time_zone' => 'Asia/Kabul',
            'is_main_branch' => true, 'country_iso2' => 'AF', 'currency_code' => 'AFN', 'default_locale_code' => 'en', 'legal_entity_id' => $entity,
        ]);
    }

    private function period(int $clinic, string $month = '2026-01', string $status = 'processing'): int
    {
        $id = DB::table('payroll_periods')->insertGetId([
            'clinic_id' => $clinic, 'legal_entity_id' => DB::table('clinic_legal_entities')->where('clinic_id', $clinic)->value('id'),
            'start_date' => $month.'-01', 'end_date' => $month.'-28', 'payment_due_on' => $month.'-28', 'status' => 'open',
        ]);
        if ($status === 'processing') {
            DB::table('payroll_periods')->where('id', $id)->update(['status' => 'processing']);
        }

        return $id;
    }

    /** @return array<string, mixed> */
    private function input(array $overrides = []): array
    {
        return $overrides + ['period_id' => $this->period, 'employee_id' => $this->employee];
    }

    private function draft(): Payroll
    {
        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();

        $payroll = Payroll::query()->where('clinic_id', 50)->latest('id')->firstOrFail();
        $this->deduct($payroll, '45.675')->assertSessionHasNoErrors();

        return $payroll->refresh();
    }

    private function deduct(Payroll $payroll, string $amount): TestResponse
    {
        return $this->post($this->url($payroll, 'items'), ['item_type' => 'deduction', 'amount' => $amount, 'description' => 'Absence']);
    }

    private function url(Payroll $payroll, string $move = ''): string
    {
        return self::URL.'/'.$payroll->id.($move === '' ? '' : '/'.$move);
    }

    /** Pays an approved payroll through its payment (table 138) and returns the payment's address. */
    private function pay(Payroll $payroll): string
    {
        $this->grant(...array_values(PayrollPaymentPolicy::ACTIONS));
        $now = now()->utc()->format('Y-m-d H:i:s');
        $account = DB::table('financial_accounts')->insertGetId([
            'clinic_id' => 50, 'legal_entity_id' => DB::table('payroll_periods')->where('id', $this->period)->value('legal_entity_id'), 'code' => 'SALARY',
            'account_name' => 'Salary account', 'account_type' => 'bank', 'currency_code' => 'AFN', 'account_identifier_encrypted' => Crypt::encryptString('1'),
            'allow_negative' => true, 'created_by' => $this->actor->id, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->post('/clinic/50/payroll-payments', ['payroll_id' => $payroll->id, 'financial_account_id' => $account,
            'paid_on' => '2026-01-28', 'idempotency_key' => 'pay-'.$payroll->id])->assertSessionHasNoErrors();
        $payment = '/clinic/50/payroll-payments/'.DB::table('payroll_payments')->max('id');
        $this->post("$payment/post")->assertSessionHasNoErrors();

        return $payment;
    }

    public function test_create_edit_approve_and_pay_round_to_the_currency_and_audit_no_amounts(): void
    {
        $payroll = $this->draft();
        $minor = (int) DB::table('currencies')->where('code', 'AFN')->value('minor_units');
        $this->assertSame(2, $minor);
        $this->assertSame(['12445.6800', '45.6800', '12400.0000'], [$payroll->gross_snapshot, $payroll->deduction_snapshot, $payroll->net_snapshot]);
        $this->assertArrayNotHasKey('net_snapshot', $payroll->toArray());
        $this->assertSame($this->actor->id, $payroll->prepared_by);

        $this->deduct($payroll, '400')->assertSessionHasNoErrors();
        $this->put($this->url($payroll))->assertSessionHasNoErrors();
        $this->assertSame('12000.0000', $payroll->fresh()->net_snapshot);
        // The only administrator may approve what they prepared.
        $this->post($this->url($payroll, 'approve'))->assertSessionHasNoErrors();
        $this->pay($payroll);

        $payroll->refresh();
        $this->assertSame('paid', $payroll->status->value);
        $this->assertSame($this->actor->id, $payroll->approved_by);
        $this->assertNotNull($payroll->approved_at);
        $logs = AuditLog::query()->where('entity_type', 'payroll')->get();
        $this->assertEqualsCanonicalizing(['clinic.payroll_created', 'clinic.payroll_updated', 'clinic.payroll_approved', 'clinic.payroll_paid'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame(50, (int) $log->clinic_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'payment_no', 'new_value' => 'PP-000001']);
        $changes = json_encode(DB::table('audit_log_changes')->whereIn('audit_log_id', $logs->pluck('id'))->pluck('new_value'), JSON_THROW_ON_ERROR);
        foreach (['12445', '12400', '12000', '445.6'] as $amount) {
            $this->assertStringNotContainsString($amount, $changes);
        }
    }

    public function test_a_payroll_cannot_be_paid_twice_and_invalid_moves_are_refused_and_audited(): void
    {
        $payroll = $this->draft();
        $this->post($this->url($payroll, 'reverse'), ['reason' => 'x'])->assertSessionHasErrors('payroll');
        $this->post($this->url($payroll, 'approve'))->assertSessionHasNoErrors();
        $this->post($this->url($payroll, 'approve'))->assertSessionHasErrors('payroll');
        $this->put($this->url($payroll))->assertSessionHasErrors('payroll');
        $this->post($this->url($payroll, 'void'), ['reason' => 'x'])->assertSessionHasErrors('payroll');
        $payment = $this->pay($payroll);
        $this->post("$payment/post")->assertSessionHasErrors('payment');
        $this->assertSame(1, AuditLog::query()->where('action', 'clinic.payroll_paid')->count());
        $this->post($this->url($payroll, 'reverse'), ['reason' => 'Wrong', 'reference' => 'R3'])->assertSessionHasErrors('payroll');
        $this->post("$payment/reverse", ['reason' => 'Wrong', 'reference' => 'R3'])->assertSessionHasNoErrors();
        $this->post($this->url($payroll, 'reverse'), [])->assertSessionHasErrors('reason');
        $this->post($this->url($payroll, 'reverse'), ['reason' => 'Wrong'])->assertSessionHasNoErrors();
        $this->post($this->url($payroll, 'approve'))->assertSessionHasErrors('payroll');

        $this->assertSame('reversed', $payroll->fresh()->status->value);
        $this->assertSame(6, AuditLog::query()->where('entity_type', 'payroll')->where('result', 'failure')->count());
    }

    public function test_one_live_payroll_per_employee_and_period_and_a_void_frees_it(): void
    {
        $first = $this->draft();
        $this->post(self::URL, $this->input())->assertSessionHasErrors('employee_id');
        $this->post($this->url($first, 'void'), [])->assertSessionHasErrors('reason');
        $this->post($this->url($first, 'void'), ['reason' => 'Mistake'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.payroll_voided']);
        $this->draft();
        $this->assertDatabaseCount('payrolls', 2);
    }

    public function test_the_approver_differs_from_the_preparer_when_another_administrator_exists(): void
    {
        $payroll = $this->draft();
        $second = User::factory()->create(['scope' => 'clinic', 'is_active' => true]);
        $branch = DB::table('clinic_branches')->where('clinic_id', 50)->value('id');
        $membership = DB::table('user_branch_memberships')->insertGetId(['user_id' => $second->id, 'clinic_id' => 50, 'branch_id' => $branch,
            'status' => 'active', 'starts_at' => '2025-01-01 00:00:00']);
        DB::table('user_branch_roles')->insert(['membership_id' => $membership,
            'role_id' => DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id'), 'assigned_by' => $this->actor->id]);

        $this->post($this->url($payroll, 'approve'))->assertSessionHasErrors('payroll');
        $this->assertSame('draft', $payroll->fresh()->status->value);
        $this->actingAs($second)->post($this->url($payroll, 'approve'))->assertSessionHasNoErrors();
        $this->assertSame($second->id, $payroll->fresh()->approved_by);
    }

    public function test_eligibility_salary_coverage_and_input_are_enforced(): void
    {
        $this->post(self::URL, [])->assertSessionHasErrors(['period_id', 'employee_id']);
        $this->post(self::URL, $this->input(['gross_snapshot' => '1', 'clinic_id' => 51, 'status' => 'paid']))->assertSessionHasErrors(['gross_snapshot', 'clinic_id', 'status']);
        $this->post(self::URL, $this->input(['deduction_snapshot' => '1']))->assertSessionHasErrors('deduction_snapshot');

        $refused = [
            $this->employee(50, 'E-SUSPENDED', status: 'suspended'),
            $this->employee(50, 'E-UNASSIGNED', assigned: false),
            $this->employee(50, 'E-UNAPPROVED', ['approved_by' => null]),
            $this->employee(50, 'E-JOINED', ['effective_from' => '2026-01-02']),
            $this->employee(50, 'E-LEFT', ['effective_to' => '2026-01-27']),
        ];
        foreach ($refused as $employee) {
            $this->post(self::URL, $this->input(['employee_id' => $employee]))->assertSessionHasErrors('employee_id');
        }
        $open = $this->period(50, '2026-03', 'open');
        $this->post(self::URL, $this->input(['period_id' => $open]))->assertSessionHasErrors('period_id');
        $this->assertDatabaseCount('payrolls', 0);
        $this->post(self::URL, $this->input(['employee_id' => $this->employee(50, 'E-LEAVE', status: 'on_leave')]))->assertSessionHasNoErrors();
    }

    public function test_approval_is_refused_after_the_salary_changes_until_the_draft_is_saved(): void
    {
        $payroll = $this->draft();
        DB::table('employee_salary_structures')->where('employee_id', $this->employee)->update(['base_salary' => '20000.0000']);
        $this->post($this->url($payroll, 'approve'))->assertSessionHasErrors('payroll');
        $this->put($this->url($payroll))->assertSessionHasNoErrors();
        $this->assertSame('20100.0000', $payroll->fresh()->gross_snapshot);
        $this->post($this->url($payroll, 'approve'))->assertSessionHasNoErrors();
    }

    public function test_another_clinic_records_cannot_be_linked_read_or_changed(): void
    {
        $foreign = $this->employee(51, 'F-1');
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $foreignPeriod = $this->period(51);
        $other = Payroll::factory()->create(['clinic_id' => 51, 'period_id' => $foreignPeriod, 'employee_id' => $foreign, 'prepared_by' => $this->actor->id]);
        $this->post(self::URL, $this->input(['employee_id' => $foreign]))->assertSessionHasErrors('employee_id');
        $this->post(self::URL, $this->input(['period_id' => $foreignPeriod]))->assertSessionHasErrors('period_id');
        $this->put(self::URL.'/'.$other->id)->assertNotFound();
        $this->post(self::URL.'/'.$other->id.'/approve')->assertNotFound();
        $this->post(self::URL.'/'.$other->id.'/void', ['reason' => 'R'])->assertNotFound();
        $this->post(self::URL.'/'.$other->id.'/reverse', ['reason' => 'R'])->assertNotFound();
        $this->get('/clinic/51/payrolls')->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('payrolls'));
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->component('clinic/payrolls/index')
            ->where('payrolls.total', 0)->has('employees', 1)->has('periods', 1));
        $this->assertDatabaseHas('payrolls', ['id' => $other->id, 'status' => 'draft']);
    }

    public function test_permissions_default_to_deny_and_amounts_need_the_sensitive_permission(): void
    {
        $payroll = $this->draft();
        $this->revoke('view_sensitive');
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('payrolls.total', 1)
            ->missing('payrolls.data.0.gross_snapshot')->missing('payrolls.data.0.net_snapshot')->missing('payrolls.data.0.deduction_snapshot')
            ->where('abilities.view', true)->where('abilities.create', false)->where('abilities.approve', false)->has('employees', 0));
        $this->post(self::URL, $this->input())->assertForbidden();
        $this->put($this->url($payroll))->assertForbidden();
        foreach (['approve', 'void', 'reverse'] as $move) {
            $this->post($this->url($payroll, $move), ['reason' => 'r', 'reference' => 'r'])->assertForbidden();
        }
        $this->revoke('view');
        $this->get(self::URL)->assertForbidden();
    }

    public function test_list_search_filter_sort_and_pagination(): void
    {
        $this->draft();
        foreach (range(1, 20) as $number) {
            $employee = $this->employee(50, sprintf('P-%02d', $number));
            Payroll::factory()->create(['clinic_id' => 50, 'period_id' => $this->period, 'employee_id' => $employee, 'prepared_by' => $this->actor->id]);
        }
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('payrolls.total', 21)->has('payrolls.data', 20));
        $this->get(self::URL.'?page=2')->assertInertia(fn (Assert $page) => $page->has('payrolls.data', 1));
        $this->get(self::URL.'?sort=employee_no&dir=asc')->assertInertia(fn (Assert $page) => $page->where('payrolls.data.0.employee_no', 'E-101'));
        $this->get(self::URL.'?q=person%20p-07')->assertInertia(fn (Assert $page) => $page->where('payrolls.total', 1));
        $this->get(self::URL.'?q=%25')->assertInertia(fn (Assert $page) => $page->where('payrolls.total', 0));
        $this->get(self::URL.'?status=paid')->assertInertia(fn (Assert $page) => $page->where('payrolls.total', 0));
        $this->get(self::URL.'?period=999')->assertInertia(fn (Assert $page) => $page->where('payrolls.total', 0));
    }

    public function test_a_period_with_payrolls_cannot_reopen_or_close_while_one_is_unfinished(): void
    {
        $period = '/clinic/50/payroll-periods/'.$this->period;
        $payroll = $this->draft();
        $this->post($period.'/return-to-open')->assertSessionHasErrors('period');
        $this->post($period.'/close')->assertSessionHasErrors('period');
        $this->post($this->url($payroll, 'approve'))->assertSessionHasNoErrors();
        $this->post($period.'/close')->assertSessionHasErrors('period');
        $payment = $this->pay($payroll);
        $this->post($period.'/close')->assertSessionHasNoErrors();
        // A reversal is still possible after closing, a replacement is not.
        $this->post("$payment/reverse", ['reason' => 'Wrong', 'reference' => 'R2'])->assertSessionHasNoErrors();
        $this->post($this->url($payroll, 'reverse'), ['reason' => 'Wrong'])->assertSessionHasNoErrors();
        $this->post(self::URL, $this->input())->assertSessionHasErrors('period_id');
    }

    public function test_database_guards_reject_invalid_rows_and_moves(): void
    {
        $columns = array_column(DB::select('PRAGMA table_info(payrolls)'), 'name');
        $this->assertSame(['id', 'clinic_id', 'period_id', 'employee_id', 'currency_code', 'status', 'gross_snapshot',
            'deduction_snapshot', 'net_snapshot', 'approved_by', 'approved_at', 'prepared_by'], $columns);
        $id = $this->draft()->id;
        $row = (array) DB::table('payrolls')->where('id', $id)->first();
        unset($row['id']);
        $table = fn () => DB::table('payrolls')->where('id', $id);
        $reject = function (callable $write): void {
            try {
                $write();
                $this->fail('The database accepted an invalid payroll write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('payrolls', 1);
            }
        };
        $second = $this->employee(50, 'G-1');
        $new = ['employee_id' => $second] + $row;

        $reject(fn () => DB::table('payrolls')->insert($row));
        $reject(fn () => DB::table('payrolls')->insertOrIgnore(['id' => $id] + $new));
        $reject(fn () => DB::table('payrolls')->insert(['status' => 'approved', 'approved_by' => $this->actor->id, 'approved_at' => now()] + $new));
        $reject(fn () => DB::table('payrolls')->insert(['net_snapshot' => '1'] + $new));
        $reject(fn () => DB::table('payrolls')->insert(['deduction_snapshot' => '99999', 'net_snapshot' => '-87553.32'] + $new));
        $reject(fn () => DB::table('payrolls')->insert(['period_id' => $this->period(50, '2026-04', 'open')] + $new));
        $reject(fn () => $table()->delete());
        $reject(fn () => $table()->update(['employee_id' => $second]));
        $reject(fn () => $table()->update(['status' => 'paid']));
        $reject(fn () => $table()->update(['status' => 'approved']));
        $reject(fn () => $table()->update(['approved_by' => $this->actor->id, 'approved_at' => now()]));
        $reject(fn () => DB::table('payroll_periods')->where('id', $this->period)->update(['status' => 'open']));
        $reject(fn () => DB::table('payroll_periods')->where('id', $this->period)->update(['status' => 'closed']));
        $table()->update(['status' => 'approved', 'approved_by' => $this->actor->id, 'approved_at' => now()]);
        $reject(fn () => $table()->update(['deduction_snapshot' => '0', 'net_snapshot' => $row['gross_snapshot']]));
        $reject(fn () => $table()->update(['status' => 'draft', 'approved_by' => null, 'approved_at' => null]));
        $table()->update(['status' => 'reversed']);
        $reject(fn () => $table()->update(['status' => 'paid']));
    }

    public function test_demo_seeder_is_idempotent_and_skips_ineligible_employees(): void
    {
        $this->employee(50, 'S-1', ['approved_by' => null]);
        $this->seed(PayrollSeeder::class);
        $this->seed(PayrollSeeder::class);
        $this->assertSame(1, DB::table('payrolls')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'clinic.payroll_created')->where('source', 'console')->count());
    }
}
