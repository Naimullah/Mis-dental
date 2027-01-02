<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\ChartOfAccount;
use App\Models\Finance\FinancialAccount;
use App\Models\Finance\InventoryCategory;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\GoodsReceiptItem;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\MeasurementUnit;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\PurchaseOrderItem;
use App\Models\Inventory\StockLocation;
use App\Models\Inventory\Supplier;
use App\Models\Inventory\SupplierInvoice;
use App\Models\Inventory\SupplierPayment;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Finance\AccountBalanceService;
use Database\Seeders\Inventory\SupplierPaymentSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class SupplierPaymentTest extends TestCase
{
    use BuildsClinicUiAdmin, BuildsExaminationFixtures, RefreshDatabase;

    private User $actor;

    private FinancialAccount $cash;

    private SupplierInvoice $bill;

    private string $url;

    private array $posting;

    private array $reversal = ['accounting_date' => '2026-02-01', 'reason' => 'Duplicate bank instruction'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->actingAs($this->actor);
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach (['supplier_invoices.view', 'financial_accounts.view', 'supplier_payments.view', 'supplier_payments.create',
            'supplier_payments.update', 'supplier_payments.post', 'supplier_payments.reverse', 'chart_of_accounts.view',
            'journal_entries.view', 'journal_entries.create', 'journal_entries.post', 'journal_entries.reverse',
            'journal_entry_lines.view', 'journal_entry_lines.create'] as $permission) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', 'clinic.'.$permission)->value('id')]);
        }
        $branch = DB::table('clinic_branches')->where('clinic_id', 50)->first();
        DB::table('accounting_periods')->insert(['clinic_id' => 50, 'legal_entity_id' => $branch->legal_entity_id,
            'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'status' => 'open']);
        $this->cash = FinancialAccount::factory()->create(['clinic_id' => 50, 'branch_id' => $branch->id, 'legal_entity_id' => $branch->legal_entity_id,
            'code' => 'CASH-AFN', 'created_by' => $this->actor->id, 'allow_negative' => true]);
        $this->posting = [
            'debit_account_id' => ChartOfAccount::factory()->create(['clinic_id' => 50, 'code' => '5000', 'account_class' => 'expense', 'normal_balance' => 'debit'])->id,
            'asset_account_id' => ChartOfAccount::factory()->create(['clinic_id' => 50, 'code' => '1000', 'account_class' => 'asset', 'normal_balance' => 'debit'])->id,
        ];
        foreach (['AFN' => 2] as $code => $units) {
            DB::table('currencies')->updateOrInsert(['code' => $code], ['english_name' => $code, 'minor_units' => $units, 'is_active' => true]);
        }
        $this->bill = $this->approvedBill($branch->id);
        $this->url = '/clinic/50/supplier-invoices/'.$this->bill->id.'/payments';
    }

    /** An approved bill of 1000 whose one line charges a posted receipt. Stock posting belongs to table 164. */
    private function approvedBill(int $branch): SupplierInvoice
    {
        MeasurementUnit::factory()->create(['code' => 'pcs', 'precision' => 0]);
        $supplier = Supplier::factory()->create(['clinic_id' => 50]);
        $item = InventoryItem::factory()->create(['clinic_id' => 50, 'base_unit_code' => 'pcs', 'lot_tracking' => false,
            'category_id' => InventoryCategory::factory()->create(['clinic_id' => 50])->id]);
        $order = PurchaseOrder::factory()->create(['clinic_id' => 50, 'branch_id' => $branch, 'supplier_id' => $supplier->id, 'currency_code' => 'AFN']);
        $line = PurchaseOrderItem::factory()->create(['clinic_id' => 50, 'purchase_order_id' => $order->id, 'item_id' => $item->id,
            'quantity' => '10', 'unit_cost_snapshot' => '100']);
        DB::table('purchase_orders')->where('id', $order->id)->update(['status' => 'approved', 'approved_by' => $this->actor->id]);
        $receipt = GoodsReceipt::factory()->forOrder($order->refresh())->create();
        $location = StockLocation::factory()->forBranch(50, $branch)->create()->id;
        $received = GoodsReceiptItem::factory()->forLine($receipt, $line, (int) $location)->create(['quantity_base' => '10']);
        $bill = SupplierInvoice::factory()->create(['clinic_id' => 50, 'supplier_id' => $supplier->id, 'supplier_invoice_no' => 'DEMO-INV',
            'total_amount' => '1000', 'created_by' => $this->actor->id]);
        DB::table('supplier_invoice_items')->insert(['clinic_id' => 50, 'supplier_invoice_id' => $bill->id,
            'goods_receipt_item_id' => $received->id, 'item_id' => $item->id, 'quantity' => 10, 'unit_price' => 100, 'line_amount' => 1000]);
        DB::statement('DROP TRIGGER IF EXISTS goods_receipts_edit');
        DB::table('goods_receipts')->where('id', $receipt->id)
            ->update(['status' => 'posted', 'received_at' => '2026-01-15 08:00:00', 'received_by' => $this->actor->id]);
        DB::table('supplier_invoices')->where('id', $bill->id)->update(['status' => 'approved', 'approved_by' => $this->actor->id]);

        return $bill->refresh();
    }

    private function fields(string $amount = '12.345'): array
    {
        return ['financial_account_id' => $this->cash->id, 'amount' => $amount, 'paid_at' => '2026-01-20T08:30:00Z'];
    }

    private function createPayment(string $number = 'P-01', string $amount = '12.345'): string
    {
        $this->post($this->url, $this->fields($amount) + ['payment_no' => $number, 'idempotency_key' => 'key-'.$number])
            ->assertRedirect()->assertSessionHasNoErrors();

        return $this->url.'/'.SupplierPayment::where('payment_no', $number)->firstOrFail()->id;
    }

    public function test_create_edit_audit_currency_rounding_and_request_identity(): void
    {
        $url = $this->createPayment();
        $this->assertSame('12.3500', SupplierPayment::sole()->amount);
        $this->put($url, $this->fields('10.004'))->assertRedirect()->assertSessionHasNoErrors();
        $this->createPayment();
        $this->assertSame('10.0000', SupplierPayment::sole()->amount);
        $this->post($this->url, $this->fields('10') + ['payment_no' => 'P-01', 'idempotency_key' => 'key-P-01'])->assertSessionHasErrors('idempotency_key');
        $this->post($this->url, $this->fields() + ['payment_no' => ' p-01 ', 'idempotency_key' => 'other'])->assertSessionHasErrors('payment_no');
        $this->put($url, $this->fields('0.004'))->assertSessionHasErrors('amount');
        $this->put($url, $this->fields() + ['status' => 'posted'])->assertSessionHasErrors('status');
        $logs = AuditLog::where('entity_type', 'supplier_payment')->orderBy('id')->get();
        $this->assertSame(['supplier_payment.created', 'supplier_payment.updated'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_currency_units_funds_and_future_payments_are_checked(): void
    {
        DB::table('currencies')->where('code', 'AFN')->update(['minor_units' => 0]);
        $url = $this->createPayment('ROUND', '12.5');
        $this->assertSame('13.0000', SupplierPayment::sole()->amount);
        DB::table('financial_accounts')->where('id', $this->cash->id)->update(['allow_negative' => false]);
        $this->patch($url.'/post', $this->posting)->assertSessionHasErrors('payment');
        $this->put($url, ['paid_at' => now()->utc()->addDay()->format('Y-m-d\TH:i:s\Z')] + $this->fields('5'))->assertSessionHasNoErrors();
        $this->patch($url.'/post', $this->posting)->assertSessionHasErrors('paid_at');
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('account_balances', 0);
        $this->assertDatabaseHas('supplier_invoices', ['status' => 'approved']);
    }

    public function test_view_does_not_authorize_writes_or_journal_selection(): void
    {
        $url = $this->createPayment();
        DB::table('role_permissions')->whereIn('permission_id', DB::table('permissions')
            ->whereIn('code', ['clinic.supplier_payments.create', 'clinic.supplier_payments.update',
                'clinic.supplier_payments.post', 'clinic.supplier_payments.reverse'])->select('id'))->delete();
        $this->get($this->url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('create', false)
            ->where('payments.data.0.edit', false)->where('payments.data.0.post', false)->has('ledger', 0));
        $this->post($this->url, $this->fields() + ['payment_no' => 'NEXT', 'idempotency_key' => 'NEXT'])->assertForbidden();
        $this->put($url, $this->fields())->assertForbidden();
        $this->patch($url.'/post', $this->posting)->assertForbidden();
        $this->patch($url.'/reverse', $this->reversal)->assertForbidden();
        $this->assertDatabaseCount('supplier_payments', 1);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_installments_settle_once_and_reversals_restore_the_account_and_invoice(): void
    {
        $first = $this->createPayment('ONE', '400');
        $second = $this->createPayment('TWO', '600');
        $excess = $this->createPayment('THREE', '700');
        $this->patch($first.'/reverse', $this->reversal)->assertSessionHasErrors('payment');
        foreach ([$first, $first] as $url) {
            $this->patch($url.'/post', $this->posting)->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertDatabaseHas('supplier_invoices', ['status' => 'partly_paid']);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseCount('journal_entry_lines', 2);
        $this->artisan('finance:review-journals 50')->expectsOutput('Review items: 0')->assertSuccessful();
        $journal = SupplierPayment::where('payment_no', 'ONE')->sole()->journal_entry_id;
        $this->assertDatabaseHas('journal_entry_lines', ['journal_entry_id' => $journal, 'debit' => 400, 'account_id' => $this->posting['debit_account_id']]);
        $this->assertDatabaseHas('journal_entry_lines', ['journal_entry_id' => $journal, 'credit' => 400, 'financial_account_id' => $this->cash->id]);
        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseCount('expense_payments', 0);
        $this->post('/clinic/50/journal-entries/'.$journal.'/reverse', $this->reversal)->assertSessionHasErrors('entry');
        $this->patch($excess.'/post', $this->posting)->assertSessionHasErrors('amount');
        $this->patch($second.'/post', $this->posting)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('supplier_invoices', ['status' => 'paid']);
        $this->assertEquals(-1000, app(AccountBalanceService::class)->rebuild(50, $this->cash->id));
        $this->put($first, $this->fields())->assertSessionHasErrors('payment');
        foreach ([$first, $first, $second] as $url) {
            $this->patch($url.'/reverse', $this->reversal)->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertDatabaseHas('supplier_invoices', ['status' => 'approved']);
        $this->assertDatabaseHas('supplier_payments', ['payment_no' => 'ONE', 'status' => 'reversed', 'journal_entry_id' => $journal]);
        $this->assertDatabaseHas('journal_entries', ['reversal_of_id' => $journal, 'status' => 'posted']);
        $this->assertDatabaseCount('journal_entries', 4);
        $this->artisan('finance:review-journals 50')->expectsOutput('Review items: 0')->assertSuccessful();
        $this->assertEquals(0, app(AccountBalanceService::class)->rebuild(50, $this->cash->id));
        $this->assertSame(2, AuditLog::where('action', 'supplier_payment.reversed')->count());
        $this->assertSame(2, AuditLog::where('action', 'supplier_payment.posted')->count());
        $this->patch($first.'/reverse', ['reason' => 'Changed reason'] + $this->reversal)->assertSessionHasErrors('payment');
        $this->patch($first.'/post', $this->posting)->assertSessionHasErrors('payment');
    }

    public function test_stock_cost_can_be_debited_to_an_asset_account_and_paid_bills_cannot_be_voided(): void
    {
        $url = $this->createPayment('STOCK', '10');
        $this->patch($url.'/post', ['debit_account_id' => $this->posting['asset_account_id']] + $this->posting)->assertSessionHasErrors('account_id');
        $inventory = ChartOfAccount::factory()->create(['clinic_id' => 50, 'code' => '1400', 'account_class' => 'asset', 'normal_balance' => 'debit'])->id;
        $this->patch($url.'/post', ['debit_account_id' => $inventory] + $this->posting)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('journal_entry_lines', ['account_id' => $inventory, 'debit' => 10]);
        $this->assertContains('supplier_payments', DB::table('journal_entries')->pluck('source_module')->all());
        try {
            DB::table('supplier_invoices')->where('id', $this->bill->id)->update(['status' => 'void']);
            $this->fail('A bill with posted payments was voided.');
        } catch (QueryException) {
            $this->assertDatabaseHas('supplier_invoices', ['id' => $this->bill->id, 'status' => 'partly_paid']);
        }
        $this->patch($url.'/reverse', $this->reversal)->assertSessionHasNoErrors();
        DB::table('supplier_invoices')->where('id', $this->bill->id)->update(['status' => 'void']);
        $this->assertDatabaseHas('supplier_invoices', ['id' => $this->bill->id, 'status' => 'void']);
    }

    public function test_failed_journal_rolls_back_balance_and_failed_reversal_leaves_no_audit(): void
    {
        $url = $this->createPayment();
        $this->patch($url.'/post', ['asset_account_id' => $this->posting['debit_account_id']] + $this->posting)->assertSessionHasErrors('account_id');
        $this->assertDatabaseCount('account_balances', 0);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->patch($url.'/post', $this->posting)->assertSessionHasNoErrors();
        $this->patch($url.'/reverse', ['accounting_date' => '2026-01-01'] + $this->reversal)->assertSessionHasErrors('accounting_date');
        DB::table('accounting_periods')->where('clinic_id', 50)->update(['ends_on' => '2026-01-31']);
        $this->patch($url.'/reverse', $this->reversal)->assertSessionHasErrors('accounting_date');
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'supplier_payment.reversed']);
        $this->assertDatabaseHas('account_balances', ['balance' => -12.35]);
    }

    public function test_tenant_links_read_write_and_permissions_are_enforced(): void
    {
        $url = $this->createPayment();
        $this->ensureClinic(51);
        $supplier = Supplier::factory()->create(['clinic_id' => 51]);
        $other = SupplierInvoice::factory()->create(['clinic_id' => 51, 'supplier_id' => $supplier->id, 'created_by' => $this->actor->id]);
        $entity = DB::table('clinic_legal_entities')->insertGetId(['clinic_id' => 51, 'country_code' => 'AF', 'legal_name' => 'Other Clinic Ltd',
            'registration_number' => 'TEST-51', 'registration_status' => 'registered', 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now()]);
        $foreign = FinancialAccount::factory()->create(['clinic_id' => 51, 'branch_id' => null, 'legal_entity_id' => $entity, 'created_by' => $this->actor->id]);
        $this->put($url, ['financial_account_id' => $foreign->id] + $this->fields())->assertSessionHasErrors('financial_account_id');
        $this->get('/clinic/50/supplier-invoices/'.$other->id.'/payments')->assertNotFound();
        $this->post('/clinic/50/supplier-invoices/'.$other->id.'/payments', $this->fields() + ['payment_no' => 'T', 'idempotency_key' => 'T'])->assertNotFound();
        $this->get(str_replace('/50/', '/51/', $this->url))->assertForbidden();
        $this->put(str_replace('/50/', '/51/', $url), $this->fields())->assertForbidden();
        DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', 'clinic.supplier_payments.view')->value('id'))->delete();
        $this->get($this->url)->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden'));
        $this->put($url, $this->fields())->assertForbidden();
        $this->assertDatabaseCount('supplier_payments', 1);
    }

    public function test_in_memory_migration_rollback_and_history_guards(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $migration = require database_path('migrations/inventory/2026_12_30_200000_create_supplier_payments_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('supplier_payments'));
        $migration->up();
        $this->assertCount(11, Schema::getColumnListing('supplier_payments'));
        $url = $this->createPayment();
        $this->delete($url)->assertMethodNotAllowed();
        foreach (['DELETE FROM supplier_payments', "UPDATE supplier_payments SET status='reversed'",
            "UPDATE supplier_payments SET payment_no='OTHER'", 'UPDATE supplier_payments SET clinic_id=51',
            "UPDATE supplier_invoices SET status='paid'",
            'UPDATE supplier_invoices SET total_amount=1'] as $sql) {
            try {
                DB::statement($sql);
                $this->fail($sql);
            } catch (QueryException $error) {
                $this->assertStringContainsString('constraint', strtolower($error->getMessage()));
            }
        }
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    public function test_list_filters_sort_pagination_and_private_key(): void
    {
        SupplierPayment::factory()->forInvoice($this->bill, $this->cash->id)->count(26)->create();
        $this->createPayment('SPX-73');
        $this->get($this->url.'?page=2&sort=payment_no&dir=asc')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('clinic/supplier-payments/index')->has('payments.data', 2)->where('payments.total', 27)
            ->where('payments.data.1.payment_no', 'SPX-73')->missing('payments.data.1.idempotency_key'));
        $this->get($this->url.'?q=spx-73&status=pending')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('payments.data', 1)->has('ledger', 2)->where('invoice.outstanding', '1000.0000')->where('create', true));
    }

    public function test_demo_seeder_only_prepares_one_audited_payment(): void
    {
        $this->seed(SupplierPaymentSeeder::class);
        $this->seed(SupplierPaymentSeeder::class);
        $this->assertDatabaseCount('supplier_payments', 1);
        $this->assertDatabaseHas('supplier_payments', ['status' => 'pending', 'journal_entry_id' => null]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'supplier_payment.created']);
    }
}
