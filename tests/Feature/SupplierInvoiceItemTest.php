<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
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
use App\Models\Inventory\SupplierInvoiceItem;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Inventory\SupplierInvoiceItemSeeder;
use Database\Seeders\Inventory\SupplierInvoiceSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 166: the lines of a supplier bill, billed against goods receipt lines. */
final class SupplierInvoiceItemTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const INVOICES = '/clinic/50/supplier-invoices';

    private User $actor;

    private int $branch;

    private Supplier $supplier;

    private GoodsReceipt $receipt;

    private GoodsReceiptItem $received;

    private SupplierInvoice $invoice;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->actingAs($this->actor);
        $this->branch = DB::table('clinic_branches')->where('clinic_id', 50)->value('id');
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach (Permission::where('code', 'like', 'clinic.supplier_invoice%')->orWhere('code', 'like', 'clinic.goods_receipt%')->pluck('id') as $id) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $id]);
        }
        foreach (['AFN' => 2, 'USD' => 2] as $code => $units) {
            DB::table('currencies')->updateOrInsert(['code' => $code], ['english_name' => $code, 'minor_units' => $units, 'is_active' => true]);
        }
        MeasurementUnit::factory()->create(['code' => 'pcs', 'precision' => 0]);
        $this->supplier = Supplier::factory()->create(['clinic_id' => 50]);
        [$this->receipt, $this->received] = $this->receive($this->supplier, '10', '2.5000');
        $this->invoice = $this->bill(['total_amount' => '15.00']);
        $this->url = self::INVOICES."/{$this->invoice->id}/items";
    }

    /** @return array{GoodsReceipt, GoodsReceiptItem} */
    private function receive(Supplier $supplier, string $quantity, string $cost, string $currency = 'AFN'): array
    {
        $item = InventoryItem::factory()->create(['clinic_id' => 50, 'base_unit_code' => 'pcs', 'lot_tracking' => false,
            'category_id' => InventoryCategory::factory()->create(['clinic_id' => 50])->id]);
        $order = PurchaseOrder::factory()->create(['clinic_id' => 50, 'branch_id' => $this->branch,
            'supplier_id' => $supplier->id, 'currency_code' => $currency]);
        $line = PurchaseOrderItem::factory()->create(['clinic_id' => 50, 'purchase_order_id' => $order->id, 'item_id' => $item->id,
            'quantity' => $quantity, 'unit_cost_snapshot' => $cost]);
        DB::table('purchase_orders')->where('id', $order->id)->update(['status' => 'approved', 'approved_by' => $this->actor->id]);
        $receipt = GoodsReceipt::factory()->forOrder($order->refresh())->create();
        $location = StockLocation::where('branch_id', $this->branch)->value('id')
            ?? StockLocation::factory()->forBranch(50, $this->branch)->create()->id;

        return [$receipt, GoodsReceiptItem::factory()->forLine($receipt, $line, (int) $location)->create(['quantity_base' => $quantity])];
    }

    /** @param array<string, mixed> $over */
    private function bill(array $over = []): SupplierInvoice
    {
        return SupplierInvoice::factory()->create(['clinic_id' => 50, 'supplier_id' => $this->supplier->id,
            'created_by' => $this->actor->id, ...$over]);
    }

    /** Stock posting belongs to table 164; here the receipt is only marked posted. */
    private function markPosted(GoodsReceipt $receipt): void
    {
        DB::statement('DROP TRIGGER IF EXISTS goods_receipts_edit');
        DB::table('goods_receipts')->where('id', $receipt->id)
            ->update(['status' => 'posted', 'received_at' => '2026-01-15 08:00:00', 'received_by' => $this->actor->id]);
    }

    /**
     * @param  array<string, mixed>  $over
     * @return array<string, mixed>
     */
    private function values(array $over = []): array
    {
        return ['goods_receipt_item_id' => $this->received->id, 'quantity' => '6', 'unit_price' => '2.5', ...$over];
    }

    private function add(array $over = []): SupplierInvoiceItem
    {
        $this->post($this->url, $this->values($over))->assertRedirect()->assertSessionHasNoErrors();

        return SupplierInvoiceItem::latest('id')->firstOrFail();
    }

    public function test_lines_are_added_edited_removed_and_audited(): void
    {
        $line = $this->add();
        $this->assertSame(['6.0000', '2.5000', '15.0000', $this->received->item_id],
            [$line->quantity, $line->unit_price, $line->line_amount, $line->item_id]);
        $this->put("{$this->url}/{$line->id}", ['quantity' => '4', 'unit_price' => '3.3333'])->assertSessionHasNoErrors();
        // 13.3332 rounds to the currency's two decimals.
        $this->assertSame('13.3300', $line->refresh()->line_amount);
        $this->put("{$this->url}/{$line->id}", ['quantity' => '4', 'unit_price' => '3.3333'])->assertSessionHasNoErrors();
        $this->put("{$this->url}/{$line->id}", $this->values())->assertSessionHasErrors('goods_receipt_item_id');
        $this->delete("{$this->url}/{$line->id}")->assertSessionHasNoErrors();
        $this->assertDatabaseCount('supplier_invoice_items', 0);

        $logs = AuditLog::where('entity_type', 'supplier_invoice_item')->get();
        $this->assertEqualsCanonicalizing(array_map(fn ($event) => 'clinic.supplier_invoice_item_'.$event,
            ['created', 'updated', 'removed']), $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame([$this->actor->id, 50], [(int) $log->actor_id, $log->clinic_id]);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_only_receipt_lines_of_the_invoices_supplier_and_currency_can_be_billed(): void
    {
        [, $otherSupplier] = $this->receive(Supplier::factory()->create(['clinic_id' => 50]), '5', '1');
        [, $otherCurrency] = $this->receive($this->supplier, '5', '1', 'USD');
        foreach ([$otherSupplier->id, $otherCurrency->id, 9999] as $id) {
            $this->post($this->url, $this->values(['goods_receipt_item_id' => $id, 'quantity' => '1']))
                ->assertSessionHasErrors('goods_receipt_item_id');
        }
        foreach (['clinic_id' => 51, 'item_id' => 1, 'line_amount' => '1', 'supplier_invoice_id' => 1] as $field => $value) {
            $this->post($this->url, $this->values([$field => $value]))->assertSessionHasErrors($field);
        }
        foreach (['0', '-1', '1.00001', 'abc'] as $quantity) {
            $this->post($this->url, $this->values(['quantity' => $quantity]))->assertSessionHasErrors('quantity');
        }
        $this->post($this->url, $this->values(['unit_price' => '-1']))->assertSessionHasErrors('unit_price');
        $this->assertDatabaseCount('supplier_invoice_items', 0);
    }

    public function test_standing_invoices_never_bill_more_than_was_received(): void
    {
        $line = $this->add();
        $this->post($this->url, $this->values(['quantity' => '1']))->assertSessionHasErrors('goods_receipt_item_id');
        $second = $this->bill();
        $url = self::INVOICES."/{$second->id}/items";
        $this->post($url, $this->values(['quantity' => '5']))->assertSessionHasErrors('quantity');
        $this->post($url, $this->values(['quantity' => '4']))->assertSessionHasNoErrors();
        $this->put("{$this->url}/{$line->id}", ['quantity' => '7', 'unit_price' => '2.5'])->assertSessionHasErrors('quantity');
        // Voiding the first bill frees what it charged.
        $this->patch(self::INVOICES."/{$this->invoice->id}/void", ['reason' => 'Wrong'])->assertSessionHasNoErrors();
        $third = $this->bill();
        $this->post(self::INVOICES."/{$third->id}/items", $this->values(['quantity' => '6']))->assertSessionHasNoErrors();
    }

    public function test_approval_needs_posted_receipts_and_lines_that_add_up(): void
    {
        $approve = self::INVOICES."/{$this->invoice->id}/approve";
        $this->patch($approve)->assertSessionHasErrors('invoice');
        $line = $this->add(['quantity' => '5']);
        $this->markPosted($this->receipt);
        $this->patch($approve)->assertSessionHasErrors('invoice');
        $this->put("{$this->url}/{$line->id}", ['quantity' => '6', 'unit_price' => '2.5'])->assertSessionHasNoErrors();
        DB::table('goods_receipts')->where('id', $this->receipt->id)->update(['status' => 'draft', 'received_at' => null, 'received_by' => null]);
        $this->patch($approve)->assertSessionHasErrors('invoice');
        $this->assertSame('draft', $this->invoice->refresh()->status->value);
        $this->markPosted($this->receipt);
        $this->patch($approve)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('supplier_invoices', ['id' => $this->invoice->id, 'status' => 'approved', 'approved_by' => $this->actor->id]);

        $this->post($this->url, $this->values())->assertSessionHasErrors('invoice');
        $this->put("{$this->url}/{$line->id}", ['quantity' => '1', 'unit_price' => '1'])->assertSessionHasErrors('invoice');
        $this->delete("{$this->url}/{$line->id}")->assertSessionHasErrors('invoice');
        $this->patch(self::INVOICES."/{$this->invoice->id}/void", ['reason' => 'Returned'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('supplier_invoices', ['id' => $this->invoice->id, 'status' => 'void']);
        $this->assertTrue(AuditLog::where('action', 'clinic.supplier_invoice_approved')->exists());
    }

    public function test_supplier_and_currency_are_locked_while_lines_exist(): void
    {
        $line = $this->add();
        $other = Supplier::factory()->create(['clinic_id' => 50])->id;
        $data = ['supplier_id' => $this->supplier->id, 'supplier_invoice_no' => $this->invoice->supplier_invoice_no,
            'invoice_date' => '2026-01-15', 'currency_code' => 'AFN', 'total_amount' => '20'];
        $url = self::INVOICES."/{$this->invoice->id}";
        $this->put($url, [...$data, 'supplier_id' => $other])->assertSessionHasErrors('supplier_id');
        $this->put($url, [...$data, 'currency_code' => 'USD'])->assertSessionHasErrors('currency_code');
        $this->put($url, $data)->assertSessionHasNoErrors();
        $this->delete("{$this->url}/{$line->id}")->assertSessionHasNoErrors();
        $this->put($url, [...$data, 'supplier_id' => $other])->assertSessionHasNoErrors();
    }

    public function test_a_billed_receipt_line_is_not_changed_or_removed(): void
    {
        $line = $this->add();
        $receipts = "/clinics/50/branches/{$this->branch}/goods-receipts/{$this->receipt->id}/items/{$this->received->id}";
        $data = ['lot_id' => null, 'stock_location_id' => $this->received->stock_location_id, 'quantity_base' => '8'];
        $this->put($receipts, $data)->assertSessionHasErrors('status');
        $this->delete($receipts)->assertSessionHasErrors('status');
        $this->patch(self::INVOICES."/{$this->invoice->id}/void", ['reason' => 'Wrong'])->assertSessionHasNoErrors();
        // A void invoice keeps its line: the receipt line may be corrected but not removed.
        $this->put($receipts, $data)->assertSessionHasNoErrors();
        $this->delete($receipts)->assertSessionHasErrors('status');
        $this->assertDatabaseHas('supplier_invoice_items', ['id' => $line->id]);
    }

    public function test_listing_searches_and_offers_what_is_open(): void
    {
        $this->add();
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->component('clinic/supplier-invoices/items')
            ->has('items.data', 1)->where('items.data.0.receipt_no', $this->receipt->receipt_no)->where('items.data.0.posted', false)
            ->where('invoice.lines_total', '15.00')->where('receiptLines.0.open_quantity', '4.0000'));
        $this->get($this->url.'?q='.$this->receipt->receipt_no)->assertInertia(fn (Assert $page) => $page->has('items.data', 1));
        $this->get($this->url.'?q=%25')->assertInertia(fn (Assert $page) => $page->has('items.data', 0));
        $this->get(self::INVOICES)->assertInertia(fn (Assert $page) => $page->where('abilities.lines', true));
    }

    public function test_each_action_needs_its_permission_and_another_clinic_is_closed(): void
    {
        $line = $this->add();
        $revoke = fn (string $code) => DB::table('role_permissions')
            ->where('permission_id', DB::table('permissions')->where('code', $code)->value('id'))->delete();
        $revoke(Permission::UPDATE_SUPPLIER_INVOICE_ITEMS);
        $this->delete("{$this->url}/{$line->id}")->assertForbidden();
        $this->put("{$this->url}/{$line->id}", ['quantity' => '1', 'unit_price' => '1'])->assertForbidden();
        $revoke(Permission::CREATE_SUPPLIER_INVOICE_ITEMS);
        $this->post($this->url, $this->values())->assertForbidden();
        $revoke(Permission::VIEW_SUPPLIER_INVOICE_ITEMS);
        $this->get($this->url)->assertForbidden();

        $this->ensureClinic(51);
        $foreign = SupplierInvoice::factory()->create(['clinic_id' => 51, 'created_by' => $this->actor->id,
            'supplier_id' => Supplier::factory()->create(['clinic_id' => 51])->id]);
        $this->get("/clinic/51/supplier-invoices/{$foreign->id}/items")->assertForbidden();
    }

    public function test_another_clinics_invoice_or_line_is_not_found(): void
    {
        $line = $this->add();
        $this->ensureClinic(51);
        $foreign = SupplierInvoice::factory()->create(['clinic_id' => 51, 'created_by' => $this->actor->id,
            'supplier_id' => Supplier::factory()->create(['clinic_id' => 51])->id]);
        $this->get(self::INVOICES."/{$foreign->id}/items")->assertNotFound();
        $this->post(self::INVOICES."/{$foreign->id}/items", $this->values())->assertNotFound();
        $this->delete(self::INVOICES."/{$this->bill()->id}/items/{$line->id}")->assertNotFound();
    }

    public function test_database_guards_and_audit_rollback(): void
    {
        $line = $this->add();
        $before = DB::table('supplier_invoice_items')->get()->toJson();
        $row = fn () => DB::table('supplier_invoice_items')->where('id', $line->id);
        $writes = [
            fn () => $row()->update(['quantity' => 11]),
            fn () => $row()->update(['item_id' => 9999]),
            fn () => DB::statement('INSERT OR REPLACE INTO supplier_invoice_items SELECT * FROM supplier_invoice_items'),
            fn () => DB::table('supplier_invoices')->where('id', $this->invoice->id)->update(['currency_code' => 'USD']),
            // Not posted yet, so the database refuses approval too.
            fn () => DB::table('supplier_invoices')->where('id', $this->invoice->id)->update(['status' => 'approved', 'approved_by' => $this->actor->id]),
            fn () => DB::table('goods_receipt_items')->where('id', $this->received->id)->update(['quantity_base' => 7]),
            fn () => DB::table('goods_receipt_items')->where('id', $this->received->id)->delete(),
        ];
        foreach ($writes as $number => $write) {
            try {
                $write();
                $this->fail("Forbidden write {$number} was accepted.");
            } catch (QueryException) {
                $this->assertSame($before, DB::table('supplier_invoice_items')->get()->toJson());
            }
        }
        DB::unprepared("CREATE TEMP TRIGGER fail_line_audit BEFORE INSERT ON audit_logs BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        $this->put("{$this->url}/{$line->id}", ['quantity' => '1', 'unit_price' => '1'])->assertServerError();
        $this->assertSame($before, DB::table('supplier_invoice_items')->get()->toJson());
    }

    public function test_local_seeding_is_idempotent(): void
    {
        User::factory()->create(['scope' => 'platform']);
        DB::table('supplier_invoices')->where('id', $this->invoice->id)->update(['status' => 'void']);
        $this->seed(SupplierInvoiceSeeder::class);
        $this->seed(SupplierInvoiceItemSeeder::class);
        $this->seed(SupplierInvoiceItemSeeder::class);
        $this->assertSame(1, SupplierInvoiceItem::count());
    }
}
