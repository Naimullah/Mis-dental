<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\InventoryCategory;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\MeasurementUnit;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\PurchaseOrderItem;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Inventory\PurchaseOrderItemSeeder;
use Database\Seeders\Inventory\PurchaseOrderSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class PurchaseOrderItemTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const DATA = ['quantity' => '3', 'unit_cost_snapshot' => '1.2350', 'expected_on' => '2026-12-30'];

    private PurchaseOrder $order;

    private InventoryItem $item;

    private User $actor;

    private string $base;

    private string $url;

    private string $header;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->actingAs($this->actor);
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach (Permission::where('code', 'like', 'clinic.purchase_order%')->pluck('id') as $id) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $id]);
        }
        $branch = DB::table('clinic_branches')->where('clinic_id', 50)->value('id');
        MeasurementUnit::factory()->create(['code' => 'pcs', 'precision' => 0]);
        $this->item = $this->makeItem(50);
        $this->order = PurchaseOrder::factory()->create(['clinic_id' => 50, 'branch_id' => $branch, 'ordered_at' => '2026-12-29 20:00:00']);
        $this->base = "/clinics/50/branches/{$branch}/purchase-orders";
        $this->header = $this->base.'/'.$this->order->id;
        $this->url = $this->header.'/items';
    }

    private function makeItem(int $clinic): InventoryItem
    {
        return InventoryItem::factory()->create([
            'clinic_id' => $clinic, 'base_unit_code' => 'pcs', 'name' => 'Dental gloves', 'sku' => 'GL-01',
            'category_id' => InventoryCategory::factory()->create(['clinic_id' => $clinic])->id,
        ]);
    }

    private function createLine(): PurchaseOrderItem
    {
        $this->post($this->url, ['item_id' => $this->item->id, ...self::DATA])->assertRedirect()->assertSessionHasNoErrors();

        return $this->order->lines()->latest('id')->firstOrFail();
    }

    public function test_create_update_archive_restore_and_signed_changes(): void
    {
        $line = $this->createLine();
        $path = $this->url.'/'.$line->id;
        $this->assertSame('1.2350', $line->unit_cost_snapshot);
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->component('clinic/purchase-order-items/index')
            ->where('order.date', '2026-12-30')->where('order.total', '3.71')->where('lines.data.0.total', '3.71')
            ->where('lines.data.0.base_unit_code', 'pcs')->where('lines.data.0.quantity', '3.0000'));
        $this->put($path, [...self::DATA, 'quantity' => '4'])->assertSessionHasNoErrors();
        $this->assertSame('4.0000', $line->fresh()->quantity);
        $this->delete($path)->assertSessionHasNoErrors();
        $this->assertSoftDeleted($line);
        $this->get($this->url.'?status=archived')->assertInertia(fn (Assert $page) => $page->where('lines.total', 1)->where('order.total', '0.00'));
        $this->patch($this->header.'/approve')->assertSessionHasErrors('status');
        $this->post($path.'/restore')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotSoftDeleted($line);
        $logs = AuditLog::where('entity_type', 'purchase_order_item')->get();
        $this->assertEqualsCanonicalizing(array_map(fn ($event) => 'purchase_order_item.'.$event,
            ['created', 'updated', 'archived', 'restored']), $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertSame($this->actor->id, $log->actor_id);
            $this->assertDatabaseHas('audit_log_changes', ['audit_log_id' => $log->id]);
        }
    }

    public function test_rounding_is_per_line_and_uses_parent_currency(): void
    {
        $this->createLine();
        $this->createLine();
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('order.total', '7.42'));
        foreach (['JPY' => [0, '4'], 'KWD' => [3, '3.705']] as $code => [$minor, $value]) {
            DB::table('currencies')->insert(['code' => $code, 'english_name' => $code, 'minor_units' => $minor, 'is_active' => true]);
            $other = PurchaseOrder::factory()->create(['clinic_id' => 50, 'branch_id' => $this->order->branch_id,
                'ordered_at' => $this->order->ordered_at, 'currency_code' => $code]);
            $url = $this->base.'/'.$other->id.'/items';
            $this->post($url, ['item_id' => $this->item->id, ...self::DATA])->assertSessionHasNoErrors();
            $this->get($url)->assertInertia(fn (Assert $page) => $page->where('order.total', $value)->where('lines.data.0.total', $value));
        }
    }

    public function test_approval_requires_live_lines_freezes_writes_and_retains_approver_after_cancel(): void
    {
        $this->patch($this->header.'/approve')->assertSessionHasErrors('status');
        $line = $this->createLine();
        $this->get($this->base)->assertInertia(fn (Assert $page) => $page->where('orders.data.0.has_lines', true)->where('abilities.approve', true));
        $this->patch($this->header.'/approve')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('purchase_orders', ['id' => $this->order->id, 'status' => 'approved', 'approved_by' => $this->actor->id]);
        $log = AuditLog::where('action', 'purchase_order.approved')->sole();
        $this->assertTrue(app(AuditTrail::class)->verify($log));
        $this->assertDatabaseHas('audit_log_changes', ['audit_log_id' => $log->id, 'field' => 'approved_by', 'new_value' => (string) $this->actor->id]);
        $this->patch($this->header.'/approve')->assertSessionHasErrors('status');
        $this->post($this->url, ['item_id' => $this->item->id, ...self::DATA])->assertSessionHasErrors('status');
        $this->put($this->url.'/'.$line->id, self::DATA)->assertSessionHasErrors('status');
        $this->delete($this->url.'/'.$line->id)->assertSessionHasErrors('status');
        $this->rejectSql(fn () => DB::table('purchase_order_items')->update(['quantity' => 4]));
        $this->rejectSql(fn () => DB::table('purchase_orders')->update(['status' => 'received']));
        $this->patch($this->header.'/cancel')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('purchase_orders', ['status' => 'cancelled', 'approved_by' => $this->actor->id]);
        $this->put($this->url.'/'.$line->id, self::DATA)->assertSessionHasErrors('status');
    }

    public function test_unit_precision_dates_and_cost_validation(): void
    {
        foreach (['quantity' => ['0', '1.1', '-2', '1.00001'], 'unit_cost_snapshot' => ['-1', '1.23456', '1e2', '99999999999999.1234'],
            'expected_on' => ['2026-12-29', '2027-02-29']] as $field => $values) {
            foreach ($values as $value) {
                $this->post($this->url, ['item_id' => $this->item->id, ...self::DATA, $field => $value])->assertSessionHasErrors($field);
            }
        }
        $this->assertDatabaseCount('purchase_order_items', 0);
        $this->post($this->url, ['item_id' => $this->item->id, ...self::DATA, 'unit_cost_snapshot' => '0'])->assertSessionHasNoErrors();
        $this->put($this->url.'/'.PurchaseOrderItem::sole()->id, ['item_id' => $this->item->id, ...self::DATA])->assertSessionHasErrors('item_id');
    }

    public function test_sqlite_rejects_decimal_overflow_before_writing_or_auditing_a_line(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite rounds these valid fixed-point values beyond the column limits.');
        }
        MeasurementUnit::factory()->create(['code' => 'kg', 'dimension' => 'mass', 'precision' => 4]);
        $this->item->update(['base_unit_code' => 'kg']);
        $line = $this->createLine();
        foreach (['quantity' => '99999999999999.9999', 'unit_cost_snapshot' => '999999999999999.9999'] as $field => $value) {
            $data = [...self::DATA, $field => $value];
            $errors = [$field => __('This value cannot be stored accurately.')];
            $this->post($this->url, ['item_id' => $this->item->id, ...$data])->assertSessionHasErrors($errors);
            $this->put($this->url.'/'.$line->id, $data)->assertSessionHasErrors($errors);
        }
        $this->assertDatabaseCount('purchase_order_items', 1);
        $this->assertSame('3.0000', $line->refresh()->quantity);
        $this->assertSame('1.2350', $line->unit_cost_snapshot);
        $this->assertSame(1, AuditLog::where('entity_type', 'purchase_order_item')->count());

        $exact = ['quantity' => '99999999999999.0000', 'unit_cost_snapshot' => '999999999999999.0000'];
        $this->put($this->url.'/'.$line->id, [...self::DATA, ...$exact])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($exact, $line->refresh()->only(array_keys($exact)));
    }

    public function test_fractional_base_units_and_exact_snapshots(): void
    {
        MeasurementUnit::factory()->create(['code' => 'kg', 'dimension' => 'mass', 'precision' => 3]);
        $this->item->update(['base_unit_code' => 'kg']);
        $values = ['item_id' => $this->item->id, ...self::DATA, 'unit_cost_snapshot' => '12.3456'];
        $this->post($this->url, [...$values, 'quantity' => '0.1251'])->assertSessionHasErrors('quantity');
        $this->post($this->url, [...$values, 'quantity' => '0.1250'])->assertRedirect()->assertSessionHasNoErrors();
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('lines.data.0.quantity', '0.1250')
            ->where('lines.data.0.unit_cost_snapshot', '12.3456')->where('order.total', '1.54'));
    }

    public function test_receipt_references_prevent_archive_and_restore(): void
    {
        $live = $this->createLine();
        $archived = $this->createLine();
        $this->delete($this->url.'/'.$archived->id)->assertRedirect()->assertSessionHasNoErrors();
        // Simulate legacy references to archived lines without altering the real receipt schema.
        DB::statement('CREATE TEMP TABLE goods_receipt_items (clinic_id BIGINT, purchase_order_item_id BIGINT)');
        foreach ([$live, $archived] as $line) {
            DB::table('goods_receipt_items')->insert(['clinic_id' => 50, 'purchase_order_item_id' => $line->id]);
        }
        $this->delete($this->url.'/'.$live->id)->assertSessionHasErrors('status');
        $this->post($this->url.'/'.$archived->id.'/restore')->assertSessionHasErrors('status');
        $this->assertNotSoftDeleted($live);
        $this->assertSoftDeleted($archived);
    }

    public function test_view_is_insufficient_for_writes_and_an_unassigned_user_is_denied(): void
    {
        $line = $this->createLine();
        DB::table('role_permissions')->whereIn('permission_id', Permission::whereIn('code', [
            Permission::CREATE_PURCHASE_ORDER_ITEMS, Permission::UPDATE_PURCHASE_ORDER_ITEMS,
            Permission::ARCHIVE_PURCHASE_ORDER_ITEMS, Permission::APPROVE_PURCHASE_ORDERS,
        ])->select('id'))->delete();
        $this->get($this->url)->assertOk();
        $this->post($this->url, ['item_id' => $this->item->id, ...self::DATA])->assertForbidden();
        $this->put($this->url.'/'.$line->id, self::DATA)->assertForbidden();
        $this->delete($this->url.'/'.$line->id)->assertForbidden();
        $this->patch($this->header.'/approve')->assertForbidden();
        $this->actingAs(User::factory()->create(['scope' => 'clinic']));
        $this->get($this->url)->assertForbidden();
        $this->delete($this->url.'/'.$line->id)->assertForbidden();
    }

    public function test_header_and_restore_guards_preserve_history_and_recheck_dates(): void
    {
        $line = $this->createLine();
        $path = $this->url.'/'.$line->id;
        $later = ['ordered_at' => '2027-01-01T10:00', 'currency_code' => 'AFN'];
        $this->put($this->header, $later)->assertSessionHasErrors('ordered_at');
        config(['purchase_order_items.held_ids.50' => [$line->id]]);
        $this->delete($path)->assertSessionHasErrors('status');
        config(['purchase_order_items.held_ids.50' => []]);
        $this->delete($path)->assertSessionHasNoErrors();
        $this->delete($this->header)->assertSessionHasErrors('status');
        $this->put($this->header, $later)->assertSessionHasNoErrors();
        config(['purchase_orders.protected_codes.50' => [$this->order->po_no]]);
        $this->post($path.'/restore')->assertSessionHasErrors('status');
        config(['purchase_orders.protected_codes.50' => []]);
        $this->post($path.'/restore')->assertSessionHasErrors('expected_on');
        DB::table('currencies')->insert(['code' => 'USD', 'english_name' => 'Dollar', 'minor_units' => 2, 'is_active' => true]);
        $this->put($this->header, [...$later, 'currency_code' => 'USD'])->assertSessionHasErrors('currency_code');
        $this->rejectSql(fn () => DB::table('purchase_orders')->update(['currency_code' => 'USD']));
        MeasurementUnit::factory()->create(['code' => 'box']);
        $this->rejectSql(fn () => DB::table('inventory_items')->update(['base_unit_code' => 'box']));
    }

    public function test_stale_item_blocks_approval_and_restore_but_can_be_archived(): void
    {
        $line = $this->createLine();
        DB::table('inventory_items')->where('id', $this->item->id)->update(['is_active' => false]);
        $this->patch($this->header.'/approve')->assertSessionHasErrors('item_id');
        $this->delete($this->url.'/'.$line->id)->assertSessionHasNoErrors();
        $this->post($this->url.'/'.$line->id.'/restore')->assertSessionHasErrors('item_id');
        $this->assertSoftDeleted($line);
    }

    public function test_clinic_branch_order_and_item_isolation(): void
    {
        $this->ensureClinic(51);
        $item = $this->makeItem(51);
        $this->post($this->url, ['item_id' => $item->id, ...self::DATA])->assertSessionHasErrors('item_id');
        $this->post($this->url, ['clinic_id' => 51, 'purchase_order_id' => 77, 'item_id' => $this->item->id, ...self::DATA])
            ->assertSessionHasErrors(['clinic_id', 'purchase_order_id']);
        foreach ([50, 51] as $clinic) {
            $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => 'OTHER', 'name' => 'Other', 'status' => 'draft']);
            $order = PurchaseOrder::factory()->create(['clinic_id' => $clinic, 'branch_id' => $branch]);
            $line = PurchaseOrderItem::factory()->create(['clinic_id' => $clinic, 'purchase_order_id' => $order->id,
                'item_id' => $clinic === 51 ? $item->id : $this->item->id]);
            $other = "/clinics/{$clinic}/branches/{$branch}/purchase-orders/{$order->id}/items";
            $this->get($other)->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('lines'));
            $this->post($other, ['item_id' => $item->id, ...self::DATA])->assertForbidden();
            $this->get($this->base.'/'.$order->id.'/items')->assertNotFound();
            $this->put($this->url.'/'.$line->id, self::DATA)->assertNotFound();
            $this->delete($this->url.'/'.$line->id)->assertNotFound();
        }
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('lines.total', 0)->has('items', 1));
        $row = ['clinic_id' => 50, 'purchase_order_id' => $this->order->id, 'item_id' => $item->id, ...self::DATA];
        $this->rejectSql(fn () => DB::table('purchase_order_items')->insert($row));
        $this->rejectSql(fn () => DB::table('purchase_order_items')->insert([...$row, 'purchase_order_id' => $order->id, 'item_id' => $this->item->id]));
    }

    public function test_line_visibility_required_for_approval_and_actions(): void
    {
        $this->createLine();
        DB::table('role_permissions')->where('permission_id', Permission::where('code', Permission::VIEW_PURCHASE_ORDER_ITEMS)->value('id'))->delete();
        $this->get($this->url)->assertForbidden();
        $this->patch($this->header.'/approve')->assertForbidden();
        $this->post($this->url, ['item_id' => $this->item->id, ...self::DATA])->assertForbidden();
        $this->get($this->base)->assertInertia(fn (Assert $page) => $page->where('abilities.lines', false)->where('abilities.approve', false));
    }

    public function test_seed_replay_pagination_sorting_and_search(): void
    {
        $this->seed(PurchaseOrderSeeder::class);
        $this->seed(PurchaseOrderItemSeeder::class);
        $this->seed(PurchaseOrderItemSeeder::class);
        $this->assertDatabaseCount('purchase_order_items', 1);
        foreach (range(1, 26) as $quantity) {
            PurchaseOrderItem::factory()->create(['clinic_id' => 50, 'purchase_order_id' => $this->order->id,
                'item_id' => $this->item->id, 'quantity' => $quantity, 'expected_on' => '2027-01-02']);
        }
        $this->get($this->url.'?q=gloves&sort=quantity&dir=desc&page=2')->assertInertia(fn (Assert $page) => $page
            ->where('lines.total', 26)->where('lines.data.0.quantity', '1.0000')->where('order.total', '4387.50'));
        $this->get($this->url.'?q=gl-01')->assertInertia(fn (Assert $page) => $page->where('lines.total', 26));
        $this->get($this->url.'?q=none')->assertInertia(fn (Assert $page) => $page->where('lines.total', 0)->where('order.total', '4387.50'));
    }

    public function test_direct_writes_and_audit_failure_rollback(): void
    {
        $line = $this->createLine();
        $this->rejectSql(fn () => $line->forceDelete());
        foreach (['quantity' => '0.5', 'expected_on' => '2027-02-29', 'unit_cost_snapshot' => '-1'] as $field => $value) {
            $this->rejectSql(fn () => DB::table('purchase_order_items')->update([$field => $value]));
        }
        DB::statement("CREATE TRIGGER reject_line_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'purchase_order_item'
            BEGIN SELECT RAISE(ABORT, 'audit failed'); END");
        $this->withoutExceptionHandling();
        try {
            $this->put($this->url.'/'.$line->id, [...self::DATA, 'quantity' => '8']);
            $this->fail('Expected audit failure');
        } catch (QueryException $error) {
            $this->assertStringContainsString('audit failed', $error->getMessage());
            $this->assertSame('3.0000', $line->fresh()->quantity);
        }
    }

    public function test_rollback_restores_pre_line_approval_guard(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $migration = require database_path('migrations/inventory/2026_12_29_150000_create_purchase_order_items_table.php');
        $migration->down();
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('purchase_order_items'));
        $this->rejectSql(fn () => DB::table('purchase_orders')->update(['status' => 'approved', 'approved_by' => $this->actor->id]));
        $migration->up();
        $this->createLine();
        $this->assertSame([], DB::select('PRAGMA foreign_key_check(purchase_order_items)'));
    }

    private function rejectSql(callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('Invalid change was accepted');
        } catch (QueryException $error) {
            $this->assertStringContainsString('constraint', strtolower($error->getMessage()));
        }
    }
}
