<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\DoctorCommissionEntry;
use App\Models\Finance\FinancialAccount;
use App\Models\Finance\Invoice;
use App\Models\Finance\InvoiceItem;
use App\Models\Finance\PatientPayment;
use App\Models\Finance\PaymentAllocation;
use App\Models\Finance\PaymentMethod;
use App\Models\Finance\Payroll;
use App\Models\Permissions\Permission;
use App\Models\TreatmentPlans\SessionProcedure;
use App\Models\TreatmentPlans\TreatmentSession;
use App\Models\Users\User;
use App\Policies\DoctorCommissionEntryPolicy;
use App\Policies\PayrollItemPolicy;
use App\Policies\PayrollPolicy;
use App\Services\Audit\AuditTrail;
use App\Services\Finance\CommissionCalculator;
use App\Services\Permissions\PermissionCatalog;
use App\Services\Roles\RoleCatalog;
use Database\Seeders\Finance\DemoDoctorCommissionEntrySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class DoctorCommissionEntryTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private ?string $procedureState = 'signed';

    private bool $mixed = false;

    private function staff(array $f, array $codes): User
    {
        $actor = User::factory()->create(['scope' => 'clinic']);
        $membership = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'],
            'user_id' => $actor->id, 'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 'alloc_'.$actor->id, 'name' => 'Billing '.$actor->id,
            'scope' => 'clinic', 'clinic_id' => $f['clinic'], 'is_system' => false]);
        foreach ($codes as $code) {
            $permission = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $membership, 'role_id' => $role, 'assigned_by' => $f['user']]);

        return $actor;
    }

    private function office(int $clinic = 87): array
    {
        DB::table('currencies')->updateOrInsert(['code' => 'AFN'], ['english_name' => 'AFN', 'minor_units' => 2, 'is_active' => true]);
        DB::table('locales')->insertOrIgnore(['code' => 'en', 'english_name' => 'English', 'text_direction' => 'LTR', 'is_active' => true]);
        $f = $this->fixture($clinic, true);
        $f['entity'] = DB::table('clinic_legal_entities')->insertGetId([
            'clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => 'Operator '.$clinic, 'registration_status' => 'registered',
            'registration_number' => 'R-'.$clinic, 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('clinic_branches')->where('id', $f['branch'])->update(['legal_entity_id' => $f['entity']]);
        $f['actor'] = $this->staff($f, [...array_values(DoctorCommissionEntryPolicy::ACTIONS), Permission::VIEW_PAYMENT_ALLOCATIONS, Permission::CREATE_PAYMENT_ALLOCATIONS, Permission::UPDATE_PAYMENT_ALLOCATIONS]);
        $f['base'] = "/clinics/$clinic/branches/{$f['branch']}";
        $f['url'] = $f['base'].'/payment-allocations';
        $f['account'] = FinancialAccount::factory()->create(['clinic_id' => $clinic, 'branch_id' => $f['branch'],
            'legal_entity_id' => $f['entity'], 'created_by' => $f['user']])->id;
        $f['method'] = PaymentMethod::factory()->create()->code;
        $f['data'] = ['payment_id' => $this->payment($f), 'invoice_id' => $this->invoice($f), 'applied_amount' => '2.345'];

        $this->actingAs($f['actor'])->withoutVite()->postJson($f['url'], $f['data'])->assertStatus(303);
        $f['allocation'] = PaymentAllocation::where('clinic_id', $clinic)->sole()->id;
        $f['contract'] = DB::table('doctor_compensation_contracts')->insertGetId([
            'clinic_id' => $clinic, 'legal_entity_id' => $f['entity'], 'dentist_id' => $f['dentist'], 'status' => 'approved',
            'compensation_type' => 'commission', 'commission_basis' => 'gross_collected', 'commission_percent' => '30.00000',
            'signed_reference' => 'TEST-DOC', 'signed_on' => '2025-12-30',
            'approved_by' => $f['user'], 'currency_code' => 'AFN', 'effective_from' => '2026-01-01',
        ]);
        DB::table('accounting_periods')->insert(['clinic_id' => $clinic, 'legal_entity_id' => $f['entity'], 'starts_on' => '2026-01-01']);
        $f['path'] = $f['base'].'/doctor-commission-entries';
        $f['input'] = ['payment_allocation_id' => $f['allocation'], 'contract_id' => $f['contract']];

        return $f;
    }

    private function payment(array $f, string $receipt = 'DEMO-087', bool $posted = true): int
    {
        $row = PatientPayment::factory()->create(['clinic_id' => $f['clinic'], 'patient_id' => $f['patient'], 'amount' => '12',
            'payment_method' => $f['method'], 'financial_account_id' => $f['account'], 'received_by' => $f['actor']->id,
            'collected_at_branch_id' => $f['branch'], 'receipt_no' => $receipt]);
        if ($posted) {
            DB::table('patient_payments')->where('id', $row->id)->update(['status' => 'posted']);
        }

        return $row->id;
    }

    private function invoice(array $f, string $number = 'DEMO-087'): int
    {
        $invoice = Invoice::factory()->create(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'legal_entity_id' => $f['entity'],
            'patient_id' => $f['patient'], 'created_by' => $f['user'], 'subtotal_snapshot' => 10, 'grand_total_snapshot' => 10]);
        if ($this->procedureState) {
            $session = TreatmentSession::factory()->state(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'], 'patient_id' => $f['patient'],
                'dentist_id' => $f['dentist'], 'plan_id' => null, 'created_by' => $f['user']])->moved(['in_progress'], $f['user'])->create();
            $path = $this->procedureState === 'signed' ? ['performed', 'signed'] : ['performed'];
            $procedure = SessionProcedure::factory()->state(['clinic_id' => $f['clinic'], 'session_id' => $session->id, 'clinic_service_id' => $f['service'],
                'plan_item_id' => null, 'actual_fee' => 10, 'currency_code' => 'AFN', 'created_by' => $f['user']])->moved($path, $f['user'])->create();
            $line = ['clinic_id' => $f['clinic'], 'invoice_id' => $invoice->id, 'created_by' => $f['user'], 'unit_price_snapshot' => 10, 'line_total_snapshot' => 10];
            InvoiceItem::factory()->create(['procedure_id' => $procedure->id] + $line);
            if ($this->mixed) {
                InvoiceItem::factory()->create(['unit_price_snapshot' => 0, 'line_total_snapshot' => 0] + $line);
            }
        }
        $event = ['clinic_id' => $f['clinic'], 'invoice_id' => $invoice->id, 'actor_id' => $f['user'], 'occurred_at' => now()->utc()];
        DB::table('invoice_events')->insert($event + ['to_status' => 'draft']);
        DB::table('invoices')->where('id', $invoice->id)->update(['status' => 'issued', 'invoice_no' => $number, 'issue_date' => '2026-12-21',
            'issued_by' => $f['user'], 'issued_at' => now()->utc(), 'issue_locale_code' => 'en', 'issue_time_zone' => 'Asia/Kabul']);
        DB::table('invoice_events')->insert($event + ['from_status' => 'draft', 'to_status' => 'issued']);

        return $invoice->id;
    }

    /** An approved commission plus a clinic administrator with a draft payroll for the dentist's employee. */
    private function commissionPayroll(array $f): array
    {
        app(PermissionCatalog::class)->sync(true);
        app(RoleCatalog::class)->sync(true);
        $this->postJson($f['path'].'/accrue', $f['input'])->assertStatus(303);
        $f['entry'] = DoctorCommissionEntry::where('clinic_id', $f['clinic'])->sole()->id;
        $this->postJson($f['path']."/{$f['entry']}/approve")->assertStatus(303);

        $admin = User::factory()->create(['scope' => 'clinic']);
        DB::table('clinics')->where('id', $f['clinic'])->update(['status' => 'active']);
        $membership = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'],
            'user_id' => $admin->id, 'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        DB::table('user_branch_roles')->insert(['membership_id' => $membership, 'role_id' => $role, 'assigned_by' => $f['user']]);
        foreach ([...array_values(PayrollPolicy::ACTIONS), ...array_values(PayrollItemPolicy::ACTIONS)] as $code) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => Permission::where('code', $code)->value('id')]);
        }

        $employee = DB::table('dentists')->where('id', $f['dentist'])->value('employee_id');
        DB::table('employees')->where('id', $employee)->update(['status' => 'active']);
        DB::table('employee_branch_assignments')->where('employee_id', $employee)->delete();
        DB::table('employee_branch_assignments')->insert(['clinic_id' => $f['clinic'], 'employee_id' => $employee, 'branch_id' => $f['branch'],
            'position_id' => DB::table('employees')->where('id', $employee)->value('position_id'), 'starts_on' => '2025-01-01', 'is_primary' => true, 'status' => 'active']);
        DB::table('employee_salary_structures')->insert(['clinic_id' => $f['clinic'], 'employee_id' => $employee, 'base_salary' => '0',
            'fixed_allowance' => '0', 'currency_code' => 'AFN', 'effective_from' => '2025-01-01', 'approved_by' => $f['user']]);
        $period = DB::table('payroll_periods')->insertGetId(['clinic_id' => $f['clinic'], 'legal_entity_id' => $f['entity'],
            'start_date' => now()->startOfMonth()->toDateString(), 'end_date' => now()->endOfMonth()->toDateString(),
            'payment_due_on' => now()->endOfMonth()->toDateString(), 'status' => 'open']);
        DB::table('payroll_periods')->where('id', $period)->update(['status' => 'processing']);

        $this->actingAs($admin);
        $f['payrolls'] = "/clinic/{$f['clinic']}/payrolls";
        $this->post($f['payrolls'], ['period_id' => $period, 'employee_id' => $employee])->assertSessionHasNoErrors();
        $f['payroll'] = Payroll::where('clinic_id', $f['clinic'])->sole()->id;
        $f['lines'] = $f['payrolls']."/{$f['payroll']}/items";
        $f['line'] = ['item_type' => 'commission', 'commission_entry_id' => $f['entry']];
        $f['admin'] = $admin;

        return $f;
    }

    public function test_a_commission_on_a_payroll_is_held_and_paid_only_once_by_it(): void
    {
        $f = $this->commissionPayroll($this->office());
        $this->get($f['lines'])->assertInertia(fn (AssertableInertia $page) => $page->has('commissions', 1));
        $this->post($f['lines'], $f['line'])->assertSessionHasNoErrors();
        $this->assertSame('0.7100', Payroll::sole()->gross_snapshot);
        $this->post($f['lines'], $f['line'])->assertSessionHasErrors('commission_entry_id');
        $this->get($f['lines'])->assertInertia(fn (AssertableInertia $page) => $page->has('commissions', 0));

        $screen = $f['path']."/{$f['entry']}";
        $this->actingAs($f['actor'])->postJson("$screen/pay", ['evidence' => 'P1'])->assertJsonValidationErrors('commission');
        $this->postJson("$screen/reverse", ['reason' => 'x'])->assertJsonValidationErrors('commission');

        $this->actingAs($f['admin'])->post($f['payrolls']."/{$f['payroll']}/approve")->assertSessionHasNoErrors();
        // The payroll becomes paid only by posting its payment (table 138).
        DB::table('role_permissions')->insertOrIgnore(Permission::where('code', 'like', 'clinic.payroll_payments.%')->pluck('id')->map(fn ($id) => [
            'role_id' => DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id'), 'permission_id' => $id,
        ])->all());
        $account = DB::table('financial_accounts')->insertGetId(['clinic_id' => $f['clinic'], 'legal_entity_id' => $f['entity'], 'code' => 'SALARY',
            'account_name' => 'Salary account', 'account_type' => 'bank', 'currency_code' => 'AFN', 'account_identifier_encrypted' => Crypt::encryptString('1'),
            'allow_negative' => true, 'created_by' => $f['user'], 'created_at' => now()->utc()->toDateTimeString(), 'updated_at' => now()->utc()->toDateTimeString()]);
        $payments = "/clinic/{$f['clinic']}/payroll-payments";
        $this->post($payments, ['payroll_id' => $f['payroll'], 'financial_account_id' => $account, 'paid_on' => now()->subDay()->toDateString(), 'idempotency_key' => 'k1', 'installment_amount' => '0.21'])
            ->assertSessionHasNoErrors();
        $payment = $payments.'/'.DB::table('payroll_payments')->value('id');

        DB::table('accounting_periods')->where('clinic_id', $f['clinic'])->update(['status' => 'closed', 'closed_by' => $f['user'], 'closed_at' => now()]);
        $this->post("$payment/post")->assertSessionHasErrors('payment');
        $this->assertDatabaseHas('doctor_commission_entries', ['id' => $f['entry'], 'status' => 'approved']);
        $this->assertDatabaseHas('payrolls', ['id' => $f['payroll'], 'status' => 'approved']);
        DB::table('accounting_periods')->where('clinic_id', $f['clinic'])->update(['status' => 'open', 'closed_by' => null, 'closed_at' => null]);
        $this->post("$payment/post")->assertSessionHasNoErrors();
        $this->assertDatabaseHas('doctor_commission_entries', ['id' => $f['entry'], 'status' => 'approved']);
        $this->post($payments, ['payroll_id' => $f['payroll'], 'financial_account_id' => $account, 'paid_on' => now()->subDay()->toDateString(), 'idempotency_key' => 'k2'])
            ->assertSessionHasNoErrors();
        $last = $payments.'/'.DB::table('payroll_payments')->max('id');
        $this->post("$last/post")->assertSessionHasNoErrors();
        $this->assertDatabaseHas('doctor_commission_entries', ['id' => $f['entry'], 'status' => 'paid']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'doctor_commission.pay', 'entity_id' => $f['entry']]);
        $this->post($f['payrolls']."/{$f['payroll']}/reverse", ['reason' => 'Wrong', 'reference' => 'R1'])->assertSessionHasErrors('payroll');

        $this->post("$payment/reverse", ['reason' => 'Bounced', 'reference' => 'R1'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('doctor_commission_entries', ['id' => $f['entry'], 'status' => 'approved']);
        $this->assertDatabaseHas('payrolls', ['id' => $f['payroll'], 'status' => 'approved']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'doctor_commission.pay_reversed', 'entity_id' => $f['entry']]);

        $this->post("$last/reverse", ['reason' => 'Bounced', 'reference' => 'R2'])->assertSessionHasNoErrors();
        // Reversing the payroll afterwards releases the commission for a later payroll.
        $this->post($f['payrolls']."/{$f['payroll']}/reverse", ['reason' => 'Wrong'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('doctor_commission_entries', ['id' => $f['entry'], 'status' => 'approved']);
    }

    public function test_voiding_a_payroll_releases_its_commission_and_the_database_keeps_one_holder(): void
    {
        $f = $this->commissionPayroll($this->office());
        $this->post($f['lines'], $f['line'])->assertSessionHasNoErrors();
        $row = (array) DB::table('payroll_items')->first();
        unset($row['id']);
        foreach ([
            fn () => DB::table('payroll_items')->insert($row),
            fn () => DB::table('payroll_items')->update(['amount' => '99']),
            fn () => DB::table('doctor_commission_entries')->where('id', $f['entry'])->update(['status' => 'paid']),
        ] as $write) {
            try {
                $write();
                $this->fail('The database accepted a second use of the commission.');
            } catch (QueryException) {
                $this->assertDatabaseCount('payroll_items', 1);
            }
        }

        $this->post($f['payrolls']."/{$f['payroll']}/void", ['reason' => 'Mistake'])->assertSessionHasNoErrors();
        $this->actingAs($f['actor'])->postJson($f['path']."/{$f['entry']}/pay", ['evidence' => 'P1'])->assertStatus(303);
        $this->assertDatabaseHas('doctor_commission_entries', ['id' => $f['entry'], 'status' => 'paid']);
    }

    public function test_accrue_approve_pay_recover_and_replace_exactly_once(): void
    {
        $f = $this->office();
        $url = $f['path'];
        $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page->component('clinic/doctor-commission-entries/index')
            ->where('doctorCommissionsUrl', $url)->has('allocations', 1)->has('contracts', 1)->has('entries.data', 0));
        $this->postJson("$url/accrue", $f['input'] + ['earned_amount' => 99])->assertJsonValidationErrors('commission');
        $this->postJson("$url/accrue", $f['input'])->assertStatus(303);
        $this->postJson("$url/accrue", $f['input'])->assertStatus(303);
        $entry = DoctorCommissionEntry::sole();
        $this->assertSame('0.7100', $entry->earned_amount);
        $this->assertSame('2.3500', $entry->basis_amount);
        $this->get($url.'?q=DEMO-087&status=accrued&sort=earned_amount&dir=asc')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('entries.data', 1)->where('entries.data.0.status', 'accrued')->has('allocations', 0));
        $path = "$url/$entry->id";
        $this->postJson("$path/pay", ['evidence' => 'P1'])->assertJsonValidationErrors('commission');
        $this->postJson("$path/approve")->assertStatus(303);
        $this->postJson("$path/approve")->assertJsonValidationErrors('commission');
        $this->postJson("$path/pay")->assertJsonValidationErrors('evidence');
        $this->postJson("$path/pay", ['evidence' => 'P1'])->assertStatus(303);
        $this->postJson("$path/reverse", ['reason' => 'Correction'])->assertJsonValidationErrors('evidence');
        $this->postJson("$path/reverse", ['evidence' => 'R1'])->assertJsonValidationErrors('reason');
        foreach ([1, 2] as $attempt) {
            $this->postJson("$path/reverse", ['reason' => 'Correction', 'evidence' => 'R1'])->assertStatus(303);
        }
        $this->postJson("$path/approve")->assertUnprocessable();
        $this->postJson("$url/accrue", $f['input'])->assertUnprocessable();
        $this->assertDatabaseHas('doctor_commission_entries', ['id' => $entry->id, 'status' => 'reversed', 'earned_amount' => 0.71]);
        $logs = AuditLog::where('entity_type', 'doctor_commission_entry')->get();
        $this->assertCount(4, $logs);
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertSame($f['actor']->id, $log->actor_id);
        }
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'evidence', 'new_value' => 'R1']);
        $this->postJson("$url/accrue", $f['input'] + ['replaces_id' => $entry->id])->assertStatus(303);
        $this->assertDatabaseCount('doctor_commission_entries', 2);
    }

    public function test_access_is_scoped_and_action_specific(): void
    {
        $a = $this->office();
        $b = $this->office(88);
        $url = $a['path'];
        $this->actingAs($a['actor'])->postJson("$url/accrue", $a['input'])->assertStatus(303);
        $id = DoctorCommissionEntry::sole()->id;
        $this->actingAs($b['actor'])->getJson($url)->assertForbidden();
        $this->postJson("$url/$id/approve")->assertForbidden();
        $this->postJson($b['path']."/$id/approve")->assertNotFound();
        $this->get($b['path'])->assertInertia(fn (AssertableInertia $page) => $page->has('entries.data', 0));
        foreach (array_keys($a['input']) as $field) {
            $this->postJson($b['path'].'/accrue', [$field => $a['input'][$field]] + $b['input'])->assertUnprocessable();
        }
        $other = DB::table('clinic_branches')->insertGetId(['clinic_id' => 87, 'code' => 'SECOND', 'name' => 'Other', 'status' => 'draft']);
        $this->actingAs($a['actor'])->getJson("/clinics/87/branches/$other/doctor-commission-entries")->assertForbidden();
        $this->getJson(str_replace('clinics/87/', 'clinics/88/', $url))->assertNotFound();
        $viewer = $this->staff($a, [Permission::VIEW_DOCTOR_COMMISSION_ENTRIES, Permission::APPROVE_DOCTOR_COMMISSION_ENTRIES]);
        $this->actingAs($viewer)->get($url)->assertInertia(fn (AssertableInertia $page) => $page->has('contracts', 0)->has('allocations', 0)->where('can.approve', false));
        $this->postJson("$url/accrue", $a['input'])->assertForbidden();
        $this->postJson("$url/$id/approve")->assertForbidden();
        $this->actingAs($this->staff($a, []))->getJson($url)->assertForbidden();
    }

    public function test_period_and_parent_guards_and_audit_failure(): void
    {
        $f = $this->office();
        $url = $f['path'];
        DB::table('accounting_periods')->update(['status' => 'closing']);
        $this->postJson("$url/accrue", $f['input'])->assertJsonValidationErrors('commission');
        DB::table('accounting_periods')->update(['status' => 'open']);
        DB::unprepared("CREATE TRIGGER stop_commission BEFORE INSERT ON audit_logs WHEN NEW.entity_type='doctor_commission_entry' BEGIN SELECT RAISE(ABORT,'audit'); END");
        $this->postJson("$url/accrue", $f['input'])->assertServerError();
        $this->assertDatabaseCount('doctor_commission_entries', 0);
        DB::statement('DROP TRIGGER stop_commission');
        $this->postJson("$url/accrue", $f['input'])->assertStatus(303);
        $id = DoctorCommissionEntry::sole()->id;
        $this->putJson($f['url'].'/'.$f['allocation'], ['reason' => 'Try', 'applied_amount' => '3'])->assertJsonValidationErrors('applied_amount');
        $table = DB::table('doctor_commission_entries');
        foreach ([
            fn () => $table->delete(),
            fn () => $table->update(['earned_amount' => 2]),
            fn () => $table->update(['status' => 'paid']),
            fn () => $table->insert((array) $table->first()),
            fn () => DB::table('payment_allocations')->update(['applied_amount' => 3]),
            fn () => DB::table('doctor_compensation_contracts')->update(['commission_percent' => 1]),
        ] as $invalid) {
            try {
                $invalid();
                $this->fail('Invalid write accepted');
            } catch (QueryException) {
                $this->assertDatabaseCount('doctor_commission_entries', 1);
            }
        }
        DB::table('accounting_periods')->update(['status' => 'closed', 'closed_by' => $f['user'], 'closed_at' => now()]);
        $this->postJson("$url/$id/approve")->assertUnprocessable();
        $this->postJson("$url/$id/reverse", ['reason' => 'late'])->assertUnprocessable();
        DB::table('accounting_periods')->delete();
        $this->postJson("$url/$id/approve")->assertUnprocessable();
    }

    public function test_contract_approval_requires_evidence_and_scoped_administrator(): void
    {
        $f = $this->commissionPayroll($this->office());
        $url = '/clinic/87/doctor-compensation-contracts';
        $this->getJson($url)->assertForbidden();
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach ([Permission::VIEW_DOCTOR_COMPENSATION_CONTRACTS, Permission::CREATE_DOCTOR_COMPENSATION_CONTRACTS, Permission::UPDATE_DOCTOR_COMPENSATION_CONTRACTS] as $code) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => Permission::where('code', $code)->value('id')]);
        }
        $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page->component('clinic/doctor-compensation-contracts/index')
            ->where('can.create', true)->has('contracts.data', 1));
        $data = ['dentist_id' => $f['dentist'], 'legal_entity_id' => $f['entity'], 'compensation_type' => 'commission',
            'commission_basis' => 'gross_collected', 'commission_percent' => '35', 'effective_from' => '2025-01-01',
            'effective_to' => '2025-12-31', 'status' => 'approved', 'currency_code' => 'AFN'];
        $this->postJson($url, $data)->assertJsonValidationErrors(['signed_reference', 'signed_on']);
        $this->postJson($url, ['status' => 'draft'] + $data)->assertStatus(303);
        $draft = DB::table('doctor_compensation_contracts')->where('status', 'draft')->sole();
        $data += ['signed_reference' => 'HR-2025-07', 'signed_on' => '2025-01-01'];
        $this->putJson("$url/$draft->id", $data)->assertStatus(303);
        $this->assertDatabaseHas('doctor_compensation_contracts', ['id' => $draft->id, 'approved_by' => $f['admin']->id, 'commission_percent' => 35]);
        $this->putJson("$url/$draft->id", $data)->assertStatus(409);
        $this->postJson($url, $data)->assertJsonValidationErrors('effective_from');
        $this->actingAs($f['actor'])->postJson($url, $data)->assertForbidden();
    }

    public function test_manual_unsigned_and_ambiguous_charges_are_flagged_without_a_commission(): void
    {
        $this->procedureState = null;
        $f = $this->office();
        $this->get($f['path'])->assertInertia(fn (AssertableInertia $page) => $page->where('allocations.0.contract_id', null));
        $this->postJson($f['path'].'/accrue', $f['input'])->assertJsonValidationErrors('commission');

        $this->procedureState = 'signed';
        $g = $this->office(88);
        $this->get($g['path'])->assertInertia(fn (AssertableInertia $page) => $page->where('allocations.0.contract_id', $g['contract'])
            ->missing('allocations.0.patient_id')->missing('contracts.0.signed_reference'));
        $contract = DB::table('doctor_compensation_contracts')->where('id', $g['contract']);
        foreach ([['signed_reference' => null], ['signed_reference' => 'REF', 'signed_on' => '2099-01-01'],
            ['signed_on' => '2025-01-01', 'effective_to' => '2026-01-02']] as $change) {
            $contract->update($change);
            $this->get($g['path'])->assertInertia(fn (AssertableInertia $page) => $page->where('allocations.0.contract_id', null));
            $this->postJson($g['path'].'/accrue', $g['input'])->assertUnprocessable();
        }
        $contract->update(['effective_to' => null]);
        DB::table('doctor_compensation_contracts')->insert(collect($contract->first())->except('id')->all());
        $this->get($g['path'])->assertInertia(fn (AssertableInertia $page) => $page->where('allocations.0.contract_id', null));
        $this->postJson($g['path'].'/accrue', $g['input'])->assertUnprocessable();
        $this->assertDatabaseCount('doctor_commission_entries', 0);
    }

    public function test_service_fee_needs_a_signed_unambiguous_procedure(): void
    {
        $this->procedureState = 'signed';
        $f = $this->office();
        DB::table('doctor_compensation_contracts')->update(['commission_basis' => 'service_fee']);
        $this->postJson($f['path'].'/accrue', $f['input'])->assertStatus(303);
        $this->assertSame(SessionProcedure::sole()->id, DoctorCommissionEntry::sole()->procedure_id);
        $this->procedureState = 'performed';
        $g = $this->office(88);
        $this->postJson($g['path'].'/accrue', $g['input'])->assertUnprocessable();
        $this->mixed = true;
        $this->procedureState = 'signed';
        $h = $this->office(89);
        $this->postJson($h['path'].'/accrue', $h['input'])->assertUnprocessable();
    }

    public function test_calculation_and_repeatable_seeder(): void
    {
        $calculator = app(CommissionCalculator::class);
        $this->assertSame('8120.0000', $calculator->calculate('gross_collected', '23200', '23500', '0', null, '35', 2)['earned_amount']);
        $this->assertSame('1.0000', $calculator->calculate('gross_collected', '1', '10', '0', null, '50', 0)['earned_amount']);
        $this->assertSame('0.1110', $calculator->calculate('net_collected', '1', '10', '1', null, '12.34567', 3)['earned_amount']);
        $this->assertSame('5.0000', $calculator->calculate('service_fee', '25', '100', '5', '80', '25', 2)['earned_amount']);
        $this->office();
        DB::table('clinics')->where('id', 87)->update(['code' => 'DEMO-KABUL']);
        $this->seed(DemoDoctorCommissionEntrySeeder::class);
        $this->seed(DemoDoctorCommissionEntrySeeder::class);
        $this->assertDatabaseCount('doctor_commission_entries', 1);
        $this->assertCount(13, Schema::getColumnListing('doctor_commission_entries'));
        $this->assertSame([], DB::select('pragma foreign_key_check'));
    }
}
