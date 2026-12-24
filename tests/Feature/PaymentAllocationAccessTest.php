<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\FinancialAccount;
use App\Models\Finance\Invoice;
use App\Models\Finance\PatientPayment;
use App\Models\Finance\PaymentAllocation;
use App\Models\Finance\PaymentMethod;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Finance\DemoPaymentAllocationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class PaymentAllocationAccessTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private const ALL = [Permission::VIEW_PAYMENT_ALLOCATIONS, Permission::CREATE_PAYMENT_ALLOCATIONS,
        Permission::UPDATE_PAYMENT_ALLOCATIONS, Permission::VIEW_PATIENT_PAYMENTS, Permission::REVERSE_PATIENT_PAYMENTS,
        Permission::VIEW_INVOICES, Permission::VOID_INVOICES];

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
        $f['actor'] = $this->staff($f, self::ALL);
        $f['base'] = "/clinics/$clinic/branches/{$f['branch']}";
        $f['url'] = $f['base'].'/payment-allocations';
        $f['account'] = FinancialAccount::factory()->create(['clinic_id' => $clinic, 'branch_id' => $f['branch'],
            'legal_entity_id' => $f['entity'], 'created_by' => $f['user']])->id;
        $f['method'] = PaymentMethod::factory()->create()->code;
        $f['data'] = ['payment_id' => $this->payment($f), 'invoice_id' => $this->invoice($f), 'applied_amount' => '2.345'];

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
        $event = ['clinic_id' => $f['clinic'], 'invoice_id' => $invoice->id, 'actor_id' => $f['user'], 'occurred_at' => now()->utc()];
        DB::table('invoice_events')->insert($event + ['to_status' => 'draft']);
        DB::table('invoices')->where('id', $invoice->id)->update(['status' => 'issued', 'invoice_no' => $number, 'issue_date' => '2026-12-21',
            'issued_by' => $f['user'], 'issued_at' => now()->utc(), 'issue_locale_code' => 'en', 'issue_time_zone' => 'Asia/Kabul']);
        DB::table('invoice_events')->insert($event + ['from_status' => 'draft', 'to_status' => 'issued']);

        return $invoice->id;
    }

    public function test_billing_walkthrough_reopens_a_paid_invoice_and_preserves_receipt_balance(): void
    {
        $f = $this->office();
        $url = $f['url'];
        $screen = $url.'?payment='.$f['data']['payment_id'];
        $this->actingAs($f['actor'])->withoutVite()->from($screen);
        $this->get($screen)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('payments.0.remaining', '12.0000')->where('invoices.0.remaining', '10.0000')
            ->has('allocations.data', 0));

        $this->post($url, ['applied_amount' => '10'] + $f['data'])->assertRedirect($screen);
        $path = $url.'/'.PaymentAllocation::sole()->id;
        $this->get($screen)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('payments.0.remaining', '2.0000')->has('invoices', 0)
            ->where('allocations.data.0.invoice_status', 'paid'));

        $this->put($path, ['applied_amount' => '10.01', 'reason' => 'Over limit'])
            ->assertRedirect($screen)->assertSessionHasErrors('applied_amount');
        $this->assertSame('10.0000', PaymentAllocation::sole()->applied_amount);
        $this->assertSame(1, AuditLog::where('entity_type', 'payment_allocation')->count());

        $this->put($path, ['applied_amount' => '8', 'reason' => 'Correct receipt split'])
            ->assertRedirect($screen)->assertSessionHasNoErrors();
        $this->get($screen)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('payments.0.remaining', '4.0000')->where('invoices.0.remaining', '2.0000')
            ->where('allocations.data.0.invoice_status', 'partly_paid')->has('allocations.data', 1));
        $this->assertSame(2, AuditLog::where('entity_type', 'payment_allocation')->count());
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'correction_reason', 'new_value' => 'Correct receipt split']);

        $viewer = $this->staff($f, [Permission::VIEW_PAYMENT_ALLOCATIONS]);
        $this->actingAs($viewer)->get($screen)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('can.create', false)->where('can.update', false)->has('payments', 0)
            ->has('invoices', 0)->where('allocations.data.0.applied_amount', '8.0000'));
        $this->put($path, ['applied_amount' => '1', 'reason' => 'Denied'])->assertForbidden();
        $this->assertSame('8.0000', PaymentAllocation::sole()->applied_amount);
    }

    public function test_create_correct_audit_and_parent_history(): void
    {
        $f = $this->office();
        $url = $f['url'];
        $this->actingAs($f['actor'])->withoutVite()->get($url.'?payment='.$f['data']['payment_id'])->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('clinic/payment-allocations/index')
                ->has('payments', 1)->has('invoices', 1)->where('paymentAllocationsUrl', $url));
        $this->postJson($url, $f['data'])->assertStatus(303);
        $row = PaymentAllocation::firstOrFail();
        $this->assertSame('2.3500', $row->applied_amount);
        $this->assertDatabaseHas('invoices', ['status' => 'partly_paid']);
        $path = "$url/$row->id";
        $time = $row->applied_at;
        $this->putJson($path, ['applied_amount' => '10'])->assertJsonValidationErrors('reason');
        $this->putJson($path, ['reason' => 'Correction', 'applied_amount' => '10'])->assertStatus(303);
        $this->assertDatabaseHas('invoices', ['status' => 'paid']);
        $this->putJson($path, ['reason' => 'Adjusted', 'applied_amount' => '8'])->assertStatus(303);
        $this->assertTrue($time->equalTo($row->refresh()->applied_at));
        $this->assertSame('8.0000', $row->applied_amount);
        $this->assertSame(['draft', 'issued', 'partly_paid', 'paid', 'partly_paid'], DB::table('invoice_events')->orderBy('id')->pluck('to_status')->all());
        $this->patchJson($f['base']."/patient-payments/$row->payment_id/reverse", ['reversal_reason' => 'Test'])->assertUnprocessable();
        $this->patchJson($f['base']."/invoices/$row->invoice_id/void", ['reason' => 'Test'])->assertUnprocessable();
        $logs = AuditLog::where('entity_type', 'payment_allocation')->get();
        $this->assertCount(3, $logs);
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            foreach (DB::table('audit_log_changes')->where('audit_log_id', $log->id)->get() as $change) {
                $this->assertTrue(app(AuditTrail::class)->verifyChange((array) $change));
            }
        }
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'applied_amount', 'old_value' => '2.3500', 'new_value' => '10.0000']);
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'correction_reason', 'new_value' => 'Adjusted']);
        $this->assertDatabaseCount('account_balances', 0);
    }

    public function test_permissions_and_tenant_boundaries(): void
    {
        $a = $this->office();
        $b = $this->office(88);
        $url = $a['url'];
        $this->actingAs($this->staff($a, []))->withoutVite()->get($url)->assertForbidden()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('errors/forbidden'));
        $this->actingAs($this->staff($a, [Permission::VIEW_PAYMENT_ALLOCATIONS]))->postJson($url, $a['data'])->assertForbidden();
        $this->putJson("$url/1", [])->assertForbidden();
        $this->actingAs($a['actor']);
        foreach (['payment_id', 'invoice_id'] as $key) {
            $this->postJson($url, [$key => $b['data'][$key]] + $a['data'])->assertUnprocessable();
        }
        $this->postJson($url, ['clinic_id' => 88] + $a['data'])->assertUnprocessable();
        $this->postJson($url, ['payment_id' => $this->payment($a, 'Pending', false)] + $a['data'])->assertUnprocessable();
        $this->postJson($url, ['invoice_id' => $this->invoice(['patient' => $a['patient2']] + $a, 'Other')] + $a['data'])->assertUnprocessable();
        $this->postJson($url, $a['data'])->assertStatus(303);
        $id = PaymentAllocation::firstOrFail()->id;
        $this->actingAs($b['actor'])->getJson($url)->assertForbidden();
        $this->getJson($b['url'])->assertJsonPath('total', 0);
        $this->putJson($b['url'].'/'.$id, ['applied_amount' => '5', 'reason' => 'test'])->assertNotFound();
        $this->putJson("$url/$id", ['applied_amount' => '5', 'reason' => 'test'])->assertForbidden();
    }

    public function test_both_limits_across_multiple_rows_and_rounding(): void
    {
        $f = $this->office();
        $url = $f['url'];
        $this->actingAs($f['actor']);
        $this->postJson($url, ['applied_amount' => '0.004'] + $f['data'])->assertUnprocessable();
        $this->postJson($url, ['applied_amount' => '8'] + $f['data'])->assertStatus(303);
        $otherInvoice = ['invoice_id' => $this->invoice($f, 'Second')];
        $otherPayment = ['payment_id' => $this->payment($f, 'Another')];
        foreach ([[$otherInvoice, '4.005', '4'], [$otherPayment, '2.005', '2']] as [$ids, $over, $exact]) {
            $this->postJson($url, $ids + ['applied_amount' => $over] + $f['data'])->assertJsonValidationErrors('applied_amount');
            $this->postJson($url, $ids + ['applied_amount' => $exact] + $f['data'])->assertStatus(303);
        }
        $this->putJson($url.'/'.PaymentAllocation::min('id'), ['applied_amount' => '8.01', 'reason' => 'test'])->assertUnprocessable();
        $this->getJson($url.'?q=Second')->assertJsonPath('total', 1);
        $this->getJson($url.'?currency=USD')->assertJsonPath('total', 0);
        $this->getJson($url.'?sort=applied_amount&dir=asc')->assertJsonPath('data.0.applied_amount', '2.0000');
    }

    public function test_currency_precision_and_immutable_links(): void
    {
        $f = $this->office();
        $this->actingAs($f['actor']);
        foreach ([0 => '2.0000', 3 => '1.5560'] as $units => $expected) {
            DB::table('currencies')->where('code', 'AFN')->update(['minor_units' => $units]);
            $this->postJson($f['url'], ['applied_amount' => '1.5555'] + $f['data'])->assertStatus(303);
            $row = PaymentAllocation::orderByDesc('id')->firstOrFail();
            $this->assertSame($expected, $row->applied_amount);
        }
        $this->putJson($f['url'].'/'.$row->id, ['applied_amount' => '1', 'reason' => 'test', 'payment_id' => 999])
            ->assertJsonValidationErrors('allocation');
        $this->assertSame('1.5560', $row->refresh()->applied_amount);
    }

    public function test_schema_protection_and_pagination(): void
    {
        $this->assertSame(['id', 'clinic_id', 'payment_id', 'invoice_id', 'applied_amount', 'currency_code', 'applied_at'], Schema::getColumnListing('payment_allocations'));
        $keys = collect(Schema::getForeignKeys('payment_allocations'))->keyBy('foreign_table');
        foreach (['patient_payments' => 'payment_id', 'invoices' => 'invoice_id'] as $table => $column) {
            $this->assertSame(['clinic_id', $column], $keys[$table]['columns']);
            $this->assertSame(['clinic_id', 'id'], $keys[$table]['foreign_columns']);
        }
        foreach (['clinic_id', 'payment_id', 'invoice_id', 'currency_code'] as $column) {
            $this->assertTrue(Schema::hasIndex('payment_allocations', [$column]));
        }
        $f = $this->office();
        $this->actingAs($f['actor']);
        for ($i = 1; $i <= 21; $i++) {
            $this->postJson($f['url'], ['applied_amount' => '0.10'] + $f['data'])->assertStatus(303);
        }
        $this->getJson($f['url'].'?page=2')->assertJsonPath('total', 21)->assertJsonCount(1, 'data');
        $row = PaymentAllocation::firstOrFail();
        foreach ([
            fn () => $row->delete(),
            fn () => DB::statement('INSERT OR REPLACE INTO payment_allocations SELECT * FROM payment_allocations WHERE id = ?', [$row->id]),
            fn () => DB::table('payment_allocations')->update(['invoice_id' => 999]),
            fn () => DB::table('payment_allocations')->update(['applied_at' => '2020-01-01']),
            fn () => DB::table('payment_allocations')->update(['applied_amount' => '1.001']),
            fn () => DB::table('payment_allocations')->update(['applied_amount' => '11']),
            fn () => PaymentAllocation::factory()->create(['clinic_id' => 88, 'applied_amount' => '1'] + $f['data']),
        ] as $invalid) {
            try {
                $invalid();
                $this->fail('Invalid change accepted');
            } catch (QueryException $e) {
                $this->assertStringContainsString('constraint', strtolower($e->getMessage()));
            }
        }
    }

    public function test_audit_failure_rolls_back_all_changes(): void
    {
        $f = $this->office();
        DB::unprepared("CREATE TRIGGER fail_allocation BEFORE INSERT ON audit_log_changes BEGIN SELECT RAISE(ABORT,'audit failure'); END");
        $this->actingAs($f['actor'])->postJson($f['url'], $f['data'])->assertStatus(500);
        $this->assertDatabaseCount('payment_allocations', 0);
        $this->assertDatabaseCount('invoice_events', 2);
        $this->assertDatabaseHas('invoices', ['status' => 'issued']);
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'payment_allocation']);
    }

    public function test_demo_is_repeatable(): void
    {
        $this->office();
        DB::table('clinics')->where('id', 87)->update(['code' => 'DEMO-KABUL']);
        $this->seed(DemoPaymentAllocationSeeder::class);
        $this->seed(DemoPaymentAllocationSeeder::class);
        $this->assertDatabaseCount('payment_allocations', 1);
    }
}
