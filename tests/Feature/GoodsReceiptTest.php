<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\InventoryCategory;
use App\Models\Inventory\GoodsReceipt;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\MeasurementUnit;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\PurchaseOrderItem;
use App\Models\Inventory\Supplier;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Inventory\GoodsReceiptSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class GoodsReceiptTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private User $actor;

    private int $branch;

    private string $base;

    private PurchaseOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->actingAs($this->actor);
        $this->branch = DB::table('clinic_branches')->where('clinic_id', 50)->value('id');
        $this->base = "/clinics/50/branches/{$this->branch}/goods-receipts";
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach (Permission::where('code', 'like', 'clinic.goods_receipts.%')
            ->orWhereIn('code', [Permission::VIEW_PURCHASE_ORDERS, Permission::CANCEL_PURCHASE_ORDERS])->pluck('id') as $id) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $id]);
        }
        MeasurementUnit::factory()->create(['code' => 'pcs', 'precision' => 0]);
        $supplier = Supplier::factory()->create(['clinic_id' => 50, 'legal_name' => 'Sterile Supplies']);
        $this->order = $this->approved(50, $this->branch, $this->actor, $supplier->id);
    }

    private function approved(int $clinic, int $branch, User $actor, ?int $supplier = null): PurchaseOrder
    {
        $item = InventoryItem::factory()->create([
            'clinic_id' => $clinic, 'base_unit_code' => 'pcs',
            'category_id' => InventoryCategory::factory()->create(['clinic_id' => $clinic])->id,
        ]);
        $order = PurchaseOrder::factory()->create([
            'clinic_id' => $clinic, 'branch_id' => $branch, 'supplier_id' => $supplier, 'po_no' => 'DEMO-PO-'.$branch,
        ]);
        PurchaseOrderItem::factory()->create(['clinic_id' => $clinic, 'purchase_order_id' => $order->id, 'item_id' => $item->id]);
        DB::table('purchase_orders')->where('id', $order->id)->update(['status' => 'approved', 'approved_by' => $actor->id]);

        return $order->refresh();
    }

    private function createDraft(): GoodsReceipt
    {
        $this->post($this->base, ['receipt_no' => ' GR-01 ', 'purchase_order_id' => $this->order->id])
            ->assertRedirect()->assertSessionHasNoErrors();

        return GoodsReceipt::where('clinic_id', 50)->where('receipt_no', 'GR-01')->sole();
    }

    public function test_create_and_correct_draft_are_scoped_and_audited_and_block_order_cancellation(): void
    {
        $receipt = $this->createDraft();
        $this->assertDatabaseHas('goods_receipts', [
            'id' => $receipt->id, 'clinic_id' => 50, 'branch_id' => $this->branch, 'supplier_id' => $this->order->supplier_id,
            'purchase_order_id' => $this->order->id, 'status' => 'draft', 'received_at' => null, 'received_by' => null,
        ]);
        $path = $this->base.'/'.$receipt->id;
        $this->put($path, ['receipt_no' => 'GR-02'])->assertRedirect()->assertSessionHasNoErrors();
        $this->put($path, ['receipt_no' => 'GR-02'])->assertSessionHasNoErrors();
        $this->get($this->base.'?q=sterile')->assertInertia(fn (Assert $p) => $p
            ->component('clinic/goods-receipts/index')->where('clinicContext.goodsReceipts', true)
            ->where('receipts.data.0.receipt_no', 'GR-02')->where('receipts.data.0.supplier', 'Sterile Supplies')
            ->where('receipts.data.0.po_no', $this->order->po_no)->where('orders.0.id', $this->order->id));
        $this->patch("/clinics/50/branches/{$this->branch}/purchase-orders/{$this->order->id}/cancel")->assertSessionHasErrors('status');
        $this->assertDatabaseHas('purchase_orders', ['id' => $this->order->id, 'status' => 'approved']);
        $logs = AuditLog::where('entity_type', 'goods_receipt')->orderBy('id')->get();
        $this->assertSame(['goods_receipt.created', 'goods_receipt.updated'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertSame($this->actor->id, $log->actor_id);
            $this->assertSame(50, $log->clinic_id);
        }
        $this->assertDatabaseHas('audit_log_changes', ['audit_log_id' => $logs->last()->id, 'field' => 'receipt_no',
            'old_value' => 'GR-01', 'new_value' => 'GR-02']);
    }

    public function test_invalid_fields_duplicates_ineligible_orders_and_unavailable_actions(): void
    {
        $path = $this->base.'/'.$this->createDraft()->id;
        foreach ([' ', str_repeat('x', 41), 'GR-01'] as $number) {
            $this->post($this->base, ['purchase_order_id' => $this->order->id, 'receipt_no' => $number])->assertSessionHasErrors('receipt_no');
        }
        $draft = PurchaseOrder::factory()->create(['clinic_id' => 50, 'branch_id' => $this->branch]);
        $this->post($this->base, ['receipt_no' => 'A', 'purchase_order_id' => $draft->id])->assertSessionHasErrors('purchase_order_id');
        $this->rejectSql(fn () => GoodsReceipt::factory()->forOrder($draft)->create());
        $this->post($this->base, ['receipt_no' => 'A', 'purchase_order_id' => $this->order->id, 'supplier_id' => null,
            'branch_id' => 2, 'clinic_id' => 51])->assertSessionHasErrors(['supplier_id', 'branch_id', 'clinic_id']);
        $this->put($path, ['receipt_no' => 'A', 'purchase_order_id' => $draft->id, 'status' => 'posted',
            'received_at' => now(), 'received_by' => $this->actor->id])->assertSessionHasErrors(['purchase_order_id', 'status', 'received_at', 'received_by']);
        $this->patch($path.'/post')->assertSessionHasErrors(['status' => __('Posting and reversal require receipt items and stock transactions.')]);
        $this->patch($path.'/reverse')->assertSessionHasErrors(['status' => __('This action is invalid for the current receipt status.')]);
        $this->assertDatabaseHas('goods_receipts', ['receipt_no' => 'GR-01', 'status' => 'draft', 'received_by' => null, 'received_at' => null]);
        $this->assertSame(1, AuditLog::where('entity_type', 'goods_receipt')->count());
        DB::table('suppliers')->where('id', $this->order->supplier_id)->update(['status' => 'blocked']);
        $this->put($path, ['receipt_no' => 'A'])->assertSessionHasErrors('purchase_order_id');
        $this->get($this->base)->assertInertia(fn (Assert $p) => $p->has('orders', 0)->where('receipts.total', 1));
    }

    public function test_database_protects_history_supplier_identity_status_and_order(): void
    {
        $receipt = $this->createDraft();
        $this->rejectSql(fn () => $receipt->delete());
        $this->rejectSql(fn () => GoodsReceipt::factory()->forOrder($this->order)->create(['supplier_id' => null]));
        $this->rejectSql(fn () => GoodsReceipt::factory()->forOrder($this->order)->create(['receipt_no' => 'GR-01']));
        $this->rejectSql(fn () => DB::statement('INSERT OR REPLACE INTO goods_receipts
            (clinic_id, branch_id, purchase_order_id, supplier_id, receipt_no)
            SELECT clinic_id, branch_id, purchase_order_id, supplier_id, receipt_no FROM goods_receipts WHERE id = ?', [$receipt->id]));
        $other = GoodsReceipt::factory()->forOrder($this->order)->create(['receipt_no' => 'GR-02']);
        $this->rejectSql(fn () => DB::statement("UPDATE OR REPLACE goods_receipts SET receipt_no = 'GR-01' WHERE id = ?", [$other->id]));
        $this->assertDatabaseCount('goods_receipts', 2);
        $this->rejectSql(fn () => DB::table('purchase_orders')->where('id', $this->order->id)->update(['status' => 'cancelled']));
        foreach ([['receipt_no' => ' '], ['status' => 'unknown'], ['received_by' => $this->actor->id], ['supplier_id' => null],
            ['id' => 999], ['status' => 'posted', 'received_at' => now(), 'received_by' => $this->actor->id],
            ['status' => 'reversed', 'received_at' => now(), 'received_by' => $this->actor->id]] as $change) {
            $this->rejectSql(fn () => DB::table('goods_receipts')->where('id', $receipt->id)->update($change));
        }
        $this->assertDatabaseHas('goods_receipts', ['id' => $receipt->id, 'receipt_no' => 'GR-01', 'status' => 'draft']);
    }

    public function test_permissions_are_separate_and_require_view(): void
    {
        $path = $this->base.'/'.$this->createDraft()->id;
        DB::table('role_permissions')->whereIn('permission_id', Permission::where('code', 'like', 'clinic.goods_receipts.%')
            ->where('code', '!=', Permission::VIEW_GOODS_RECEIPTS)->select('id'))->delete();
        $this->get($this->base)->assertInertia(fn (Assert $p) => $p->has('orders', 0)->where('abilities.update', false));
        $this->post($this->base)->assertForbidden();
        $this->put($path)->assertForbidden();
        $this->patch($path.'/post')->assertForbidden();
        $this->patch($path.'/reverse')->assertForbidden();
        DB::table('role_permissions')->where('permission_id', Permission::where('code', Permission::VIEW_GOODS_RECEIPTS)->value('id'))->delete();
        $this->get($this->base)->assertForbidden()->assertInertia(fn (Assert $p) => $p->component('errors/forbidden')->missing('receipts'));
    }

    public function test_other_clinics_and_unassigned_branches_cannot_link_read_or_modify_receipts(): void
    {
        $own = $this->createDraft();
        foreach ([50, 51] as $clinic) {
            $this->ensureClinic($clinic);
            DB::table('clinics')->where('id', $clinic)->update(['status' => 'active']);
            $entity = DB::table('clinic_legal_entities')->where('clinic_id', $clinic)->value('id')
                ?? DB::table('clinic_legal_entities')->insertGetId([
                    'clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => 'Other Ltd', 'registration_number' => 'TEST-51',
                    'registration_status' => 'registered', 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
                ]);
            $branch = DB::table('clinic_branches')->insertGetId([
                'clinic_id' => $clinic, 'code' => 'OTHER', 'name' => 'Other', 'status' => 'active', 'time_zone' => 'Asia/Kabul',
                'is_main_branch' => $clinic === 51, 'country_iso2' => 'AF', 'currency_code' => 'AFN', 'default_locale_code' => 'en', 'legal_entity_id' => $entity,
            ]);
            $actor = User::factory()->create(['scope' => 'clinic']);
            DB::table('user_branch_memberships')->insert(['clinic_id' => $clinic, 'branch_id' => $branch, 'user_id' => $actor->id,
                'status' => 'active', 'starts_at' => now()->subDay(), 'is_primary' => true]);
            $other = $this->approved($clinic, $branch, $actor);
            $receipt = GoodsReceipt::factory()->forOrder($other)->create(['receipt_no' => $clinic === 51 ? 'GR-01' : 'GR-02']);
            $url = "/clinics/{$clinic}/branches/{$branch}/goods-receipts";
            $this->get($url)->assertForbidden();
            $this->put($url.'/'.$receipt->id, ['receipt_no' => 'OTHER'])->assertForbidden();
            $this->post($this->base, ['receipt_no' => 'NEW', 'purchase_order_id' => $other->id])->assertSessionHasErrors('purchase_order_id');
            $this->put($this->base.'/'.$receipt->id, ['receipt_no' => 'OTHER'])->assertNotFound();
            $this->patch($this->base.'/'.$receipt->id.'/post')->assertNotFound();
            $this->rejectSql(fn () => GoodsReceipt::factory()->forOrder($other)->create(['clinic_id' => 50, 'branch_id' => $this->branch]));
        }
        $this->put($this->base.'/'.$own->id, ['receipt_no' => 'GR-02'])->assertSessionHasErrors('receipt_no');
        $this->get($this->base)->assertInertia(fn (Assert $p) => $p->where('receipts.total', 1)->has('orders', 1));
    }

    public function test_migration_seeding_search_sort_filter_and_pagination(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $migration = require database_path('migrations/inventory/2026_12_29_170000_create_goods_receipts_table.php');
        $migration->down();
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('goods_receipts'));
        $this->get($this->base)->assertForbidden();
        $migration->up();
        $this->assertSame(['id', 'clinic_id', 'branch_id', 'purchase_order_id', 'supplier_id', 'receipt_no', 'received_at', 'status', 'received_by'],
            DB::getSchemaBuilder()->getColumnListing('goods_receipts'));
        $this->seed(GoodsReceiptSeeder::class);
        $this->seed(GoodsReceiptSeeder::class);
        $this->assertDatabaseCount('goods_receipts', 1);
        $this->assertDatabaseHas('goods_receipts', ['receipt_no' => 'DEMO-GR-'.$this->branch, 'status' => 'draft']);
        foreach (range(1, 26) as $n) {
            GoodsReceipt::factory()->forOrder($this->order)->create(['receipt_no' => sprintf('REC-%02d', $n)]);
        }
        $this->get($this->base.'?q=rec-&sort=receipt_no&dir=asc&page=2&status=draft')
            ->assertInertia(fn (Assert $p) => $p->where('receipts.total', 26)->where('receipts.data.0.receipt_no', 'REC-26'));
        $this->get($this->base.'?q=demo-po')->assertInertia(fn (Assert $p) => $p->where('receipts.total', 27));
        $this->get($this->base.'?status=reversed')->assertInertia(fn (Assert $p) => $p->where('receipts.total', 0));
        $this->assertSame([], DB::select('PRAGMA foreign_key_check(goods_receipts)'));
    }

    public function test_failed_audit_rolls_back_the_draft(): void
    {
        DB::statement("CREATE TRIGGER reject_receipt_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'goods_receipt'
            BEGIN SELECT RAISE(ABORT, 'audit failed'); END");
        $this->withoutExceptionHandling();
        try {
            $this->post($this->base, ['receipt_no' => 'GR-01', 'purchase_order_id' => $this->order->id]);
            $this->fail('Expected an audit failure.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('audit failed', $error->getMessage());
            $this->assertDatabaseCount('goods_receipts', 0);
        }
    }

    private function rejectSql(callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('Expected a database constraint violation.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('constraint', strtolower($error->getMessage()));
        }
    }
}
