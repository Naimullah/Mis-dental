<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\InventoryCategory;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\GoodsReceiptItem;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryLot;
use App\Models\Inventory\MeasurementUnit;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\PurchaseOrderItem;
use App\Models\Inventory\StockLocation;
use App\Models\Inventory\Supplier;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Inventory\GoodsReceiptItemSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class GoodsReceiptItemTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private User $actor;

    private int $branch;

    private string $url;

    private GoodsReceipt $receipt;

    private PurchaseOrderItem $plain;

    private PurchaseOrderItem $tracked;

    private InventoryLot $lot;

    private StockLocation $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->actingAs($this->actor);
        $this->branch = DB::table('clinic_branches')->where('clinic_id', 50)->value('id');
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach (Permission::where('code', 'like', 'clinic.goods_receipts.%')
            ->orWhere('code', 'like', 'clinic.goods_receipt_items.%')
            ->orWhereIn('code', [Permission::VIEW_STOCK_LOCATIONS, Permission::UPDATE_STOCK_LOCATIONS])->pluck('id') as $id) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $id]);
        }
        MeasurementUnit::factory()->create(['code' => 'pcs', 'precision' => 0]);
        $order = PurchaseOrder::factory()->create([
            'clinic_id' => 50, 'branch_id' => $this->branch,
            'supplier_id' => Supplier::factory()->create(['clinic_id' => 50])->id,
        ]);
        $this->plain = $this->orderLine($order, false, '10', '2.5000');
        $this->tracked = $this->orderLine($order, true, '5', '7.0000');
        DB::table('purchase_orders')->where('id', $order->id)->update(['status' => 'approved', 'approved_by' => $this->actor->id]);
        $this->receipt = GoodsReceipt::factory()->forOrder($order->refresh())->create();
        $this->lot = InventoryLot::factory()->forItem(InventoryItem::findOrFail($this->tracked->item_id))->create();
        $this->location = StockLocation::factory()->forBranch(50, $this->branch)->create();
        $this->url = "/clinics/50/branches/{$this->branch}/goods-receipts/{$this->receipt->id}/items";
    }

    private function orderLine(PurchaseOrder $order, bool $lots, string $quantity, string $cost): PurchaseOrderItem
    {
        $item = InventoryItem::factory()->create([
            'clinic_id' => 50, 'base_unit_code' => 'pcs', 'lot_tracking' => $lots,
            'category_id' => InventoryCategory::factory()->create(['clinic_id' => 50])->id,
        ]);

        return PurchaseOrderItem::factory()->create([
            'clinic_id' => 50, 'purchase_order_id' => $order->id, 'item_id' => $item->id,
            'quantity' => $quantity, 'unit_cost_snapshot' => $cost,
        ]);
    }

    /** @return array<string,mixed> */
    private function values(array $over = []): array
    {
        return [...['purchase_order_item_id' => $this->plain->id, 'lot_id' => null,
            'stock_location_id' => $this->location->id, 'quantity_base' => '6'], ...$over];
    }

    private function add(array $over = []): GoodsReceiptItem
    {
        $this->post($this->url, $this->values($over))->assertRedirect()->assertSessionHasNoErrors();

        return GoodsReceiptItem::latest('id')->firstOrFail();
    }

    public function test_post_and_compensate_reconcile_stock_order_and_lot_assignment(): void
    {
        $role = DB::table('roles')->where('code', 'clinic_admin')->value('id');
        foreach (Permission::whereIn('code', [Permission::VIEW_STOCK_TRANSACTIONS, Permission::VIEW_STOCK_TRANSACTION_LINES,
            Permission::POST_STOCK_TRANSACTIONS, Permission::REVERSE_STOCK_TRANSACTIONS, Permission::VIEW_INVENTORY_LOTS])->pluck('id') as $id) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $id]);
        }
        $this->add();
        $this->add(['purchase_order_item_id' => $this->tracked->id, 'lot_id' => $this->lot->id, 'quantity_base' => '5']);
        $path = dirname($this->url);
        $this->patch($path.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->patch($path.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('stock_transactions', 1);
        $this->assertDatabaseCount('stock_transaction_lines', 2);
        $this->assertDatabaseCount('stock_balances', 2);
        $this->assertDatabaseHas('stock_balances', ['clinic_id' => 50, 'lot_id' => null, 'quantity_base' => 6]);
        $this->assertDatabaseHas('stock_balances', ['clinic_id' => 50, 'lot_id' => $this->lot->id, 'quantity_base' => 5]);
        $this->assertDatabaseHas('inventory_lot_locations', ['lot_id' => $this->lot->id, 'stock_location_id' => $this->location->id]);
        $this->assertDatabaseHas('purchase_orders', ['id' => $this->receipt->purchase_order_id, 'status' => 'partly_received']);
        $this->assertDatabaseHas('goods_receipts', ['id' => $this->receipt->id, 'received_by' => $this->actor->id, 'status' => 'posted']);
        $next = GoodsReceipt::factory()->forOrder(PurchaseOrder::findOrFail($this->receipt->purchase_order_id))->create();
        $url = dirname($path).'/'.$next->id;
        $this->post($url.'/items', $this->values())->assertSessionHasNoErrors();
        $this->patch($url.'/post')->assertSessionHasErrors('status');
        $this->put($url.'/items/'.GoodsReceiptItem::latest('id')->firstOrFail()->id, ['quantity_base' => '4', 'lot_id' => null, 'stock_location_id' => $this->location->id])->assertSessionHasNoErrors();
        $this->patch($url.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('purchase_orders', ['id' => $this->receipt->purchase_order_id, 'status' => 'received']);
        foreach ([$url, $path, $path] as $source) {
            $this->patch($source.'/reverse', ['reason' => 'Count corrected'])->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertDatabaseHas('purchase_orders', ['id' => $this->receipt->purchase_order_id, 'status' => 'approved']);
        $this->assertDatabaseCount('stock_transactions', 4);
        $this->assertEquals(0, DB::table('stock_transaction_lines')->sum('quantity_delta_base'));
        $this->assertSame(2, DB::table('stock_balances')->where('quantity_base', 0)->count());
    }

    public function test_add_edit_and_remove_copy_the_order_values_and_are_audited(): void
    {
        $line = $this->add();
        $this->assertDatabaseHas('goods_receipt_items', ['id' => $line->id, 'clinic_id' => 50,
            'goods_receipt_id' => $this->receipt->id, 'item_id' => $this->plain->item_id, 'lot_id' => null]);
        $this->assertSame('2.5000', $line->unit_cost_snapshot);
        $this->put($this->url.'/'.$line->id, ['stock_location_id' => $this->location->id, 'quantity_base' => '10'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('10.0000', $line->refresh()->quantity_base);
        $this->get($this->url.'?q=sku')->assertInertia(fn (Assert $page) => $page
            ->component('clinic/goods-receipt-items/index')->where('receipt.draft', true)
            ->where('lines.data.0.quantity_base', '10.0000')->where('lines.data.0.location_code', $this->location->code)
            ->has('orderLines', 2)->where('lots.0.id', $this->lot->id)->where('locations.0.id', $this->location->id));
        $this->get("/clinics/50/branches/{$this->branch}/goods-receipts")
            ->assertInertia(fn (Assert $page) => $page->where('viewItems', true));
        $this->delete($this->url.'/'.$line->id)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('goods_receipt_items', ['id' => $line->id]);
        $logs = AuditLog::where('entity_type', 'goods_receipt_item')->orderBy('id')->get();
        $this->assertSame(['goods_receipt_item.created', 'goods_receipt_item.updated', 'goods_receipt_item.removed'],
            $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->assertDatabaseHas('audit_log_changes', ['audit_log_id' => $logs->last()->id, 'field' => 'quantity_base', 'new_value' => null]);
    }

    public function test_quantities_lots_and_locations_are_validated(): void
    {
        foreach (['0', '1.5', '11', '-1', '1.00001'] as $quantity) {
            $this->post($this->url, $this->values(['quantity_base' => $quantity]))->assertSessionHasErrors('quantity_base');
        }
        $this->add();
        // 6 already received in this receipt leaves 4 of the 10 ordered.
        $this->post($this->url, $this->values(['quantity_base' => '5']))->assertSessionHasErrors('quantity_base');
        $this->add(['quantity_base' => '4']);
        $this->post($this->url, $this->values(['lot_id' => $this->lot->id, 'quantity_base' => '1']))->assertSessionHasErrors();

        $lotted = ['purchase_order_item_id' => $this->tracked->id, 'quantity_base' => '1'];
        $this->post($this->url, $this->values($lotted))->assertSessionHasErrors('lot_id');
        $other = InventoryLot::factory()->forItem(InventoryItem::findOrFail($this->orderLine(
            PurchaseOrder::factory()->create(['clinic_id' => 50, 'branch_id' => $this->branch]), true, '1', '1')->item_id))->create();
        $this->post($this->url, $this->values($lotted + ['x' => 1, 'lot_id' => $other->id]))->assertSessionHasErrors('lot_id');
        $expired = InventoryLot::factory()->forItem(InventoryItem::findOrFail($this->tracked->item_id))
            ->create(['received_on' => null, 'expiry_date' => today()->subDays(3)->toDateString()]);
        $this->post($this->url, [...$this->values($lotted), 'lot_id' => $expired->id])->assertSessionHasErrors('lot_id');
        $this->post($this->url, [...$this->values($lotted), 'lot_id' => $this->lot->id])->assertSessionHasNoErrors();

        $inactive = StockLocation::factory()->forBranch(50, $this->branch)->create(['status' => 'inactive']);
        $this->post($this->url, [...$this->values($lotted), 'lot_id' => $this->lot->id, 'stock_location_id' => $inactive->id])
            ->assertSessionHasErrors('stock_location_id');
        $this->post($this->url, $this->values(['item_id' => 1, 'unit_cost_snapshot' => '1']))
            ->assertSessionHasErrors(['item_id', 'unit_cost_snapshot']);
        $this->assertSame(3, GoodsReceiptItem::count());
    }

    public function test_other_orders_branches_and_clinics_are_rejected(): void
    {
        $foreignOrder = PurchaseOrder::factory()->create(['clinic_id' => 50, 'branch_id' => $this->branch]);
        $foreign = $this->orderLine($foreignOrder, false, '5', '1');
        $this->post($this->url, $this->values(['purchase_order_item_id' => $foreign->id]))
            ->assertSessionHasErrors('purchase_order_item_id');
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'OTHER', 'name' => 'Other', 'is_main_branch' => 0,
            'status' => 'active', 'legal_entity_id' => DB::table('clinic_legal_entities')->where('clinic_id', 50)->value('id'),
            'time_zone' => 'Asia/Kabul', 'country_iso2' => 'AF', 'currency_code' => 'AFN', 'default_locale_code' => 'en']);
        $elsewhere = StockLocation::factory()->forBranch(50, $branch)->create();
        $this->post($this->url, $this->values(['stock_location_id' => $elsewhere->id]))->assertSessionHasErrors('stock_location_id');
        $this->post("/clinics/50/branches/{$this->branch}/goods-receipts/999999/items", $this->values())->assertNotFound();
        $this->get(str_replace('/clinics/50/', '/clinics/999999/', $this->url))->assertNotFound();
        $this->assertSame(0, GoodsReceiptItem::count());
    }

    public function test_view_alone_cannot_write_and_an_unassigned_user_is_denied(): void
    {
        $line = $this->add();
        DB::table('role_permissions')->whereIn('permission_id', Permission::whereIn('code', [
            Permission::CREATE_GOODS_RECEIPT_ITEMS, Permission::UPDATE_GOODS_RECEIPT_ITEMS,
        ])->select('id'))->delete();
        $this->get($this->url)->assertOk();
        $this->post($this->url, $this->values())->assertForbidden();
        $this->put($this->url.'/'.$line->id, ['stock_location_id' => $this->location->id, 'quantity_base' => '1'])->assertForbidden();
        $this->delete($this->url.'/'.$line->id)->assertForbidden();
        $this->actingAs(User::factory()->create(['scope' => 'clinic']));
        $this->get($this->url)->assertForbidden();
    }

    public function test_database_guards_and_parent_records_in_use(): void
    {
        $line = $this->add();
        foreach ([['unit_cost_snapshot' => 9], ['quantity_base' => 11], ['lot_id' => $this->lot->id], ['item_id' => $this->tracked->item_id]] as $change) {
            $this->assertDatabaseRefuses(fn () => DB::table('goods_receipt_items')->where('id', $line->id)->update($change));
        }
        $this->patch("/clinics/50/branches/{$this->branch}/stock-locations/{$this->location->id}/deactivate")
            ->assertSessionHasErrors('status');
        $this->assertDatabaseRefuses(fn () => DB::table('stock_locations')->where('id', $this->location->id)->update(['status' => 'inactive']));
        $this->add(['purchase_order_item_id' => $this->tracked->id, 'lot_id' => $this->lot->id, 'quantity_base' => '1']);
        $this->assertDatabaseRefuses(fn () => DB::table('inventory_lots')->where('id', $this->lot->id)->delete());
        DB::table('goods_receipt_items')->delete();
        $this->patch("/clinics/50/branches/{$this->branch}/stock-locations/{$this->location->id}/deactivate")
            ->assertSessionHasNoErrors();
    }

    public function test_seeder_is_repeatable_and_the_migration_reverses(): void
    {
        $this->seed(GoodsReceiptItemSeeder::class);
        $this->seed(GoodsReceiptItemSeeder::class);
        $this->assertSame(1, GoodsReceiptItem::count());
        $migration = require database_path('migrations/inventory/2026_12_29_230000_create_goods_receipt_items_table.php');
        $migration->down();
        $this->assertFalse(\Schema::hasTable('goods_receipt_items'));
        $migration->up();
        $this->assertTrue(\Schema::hasTable('goods_receipt_items'));
    }

    private function assertDatabaseRefuses(callable $write): void
    {
        try {
            $write();
            $this->fail('The database accepted a guarded write.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
