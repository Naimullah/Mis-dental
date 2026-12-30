<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\Supplier;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Inventory\PurchaseOrderSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class PurchaseOrderTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const DETAILS = ['currency_code' => 'AFN', 'ordered_at' => '2026-12-29T04:30'];

    private string $url;

    private int $branch;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->actingAs($this->actor);
        $this->branch = DB::table('clinic_branches')->where('clinic_id', 50)->value('id');
        $this->url = "/clinics/50/branches/{$this->branch}/purchase-orders";
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach (Permission::where('code', 'like', 'clinic.purchase_orders.%')
            ->orWhere('code', Permission::VIEW_PURCHASE_ORDER_ITEMS)->pluck('id') as $id) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $id]);
        }
    }

    private function createOrder(?int $supplier = null): PurchaseOrder
    {
        $this->post($this->url, ['po_no' => ' PO-01 ', 'supplier_id' => $supplier, ...self::DETAILS])
            ->assertRedirect()->assertSessionHasNoErrors();

        return PurchaseOrder::where('clinic_id', 50)->where('po_no', 'PO-01')->sole();
    }

    public function test_create_update_archive_restore_cancel_and_signed_changes(): void
    {
        $order = $this->createOrder();
        $path = $this->url.'/'.$order->id;
        $supplier = Supplier::factory()->create(['clinic_id' => 50, 'legal_name' => 'Sample Supplies']);
        $this->put($path, ['supplier_id' => $supplier->id, ...self::DETAILS, 'ordered_at' => '2026-12-29T10:01:02'])
            ->assertSessionHasNoErrors();
        $this->get($this->url.'?q=supplies')->assertInertia(fn (Assert $page) => $page
            ->component('clinic/purchase-orders/index')->where('clinicContext.purchaseOrders', true)
            ->where('orders.data.0.supplier', 'Sample Supplies')->where('orders.data.0.ordered_at', '2026-12-29T10:01:02')
            ->where('orders.data.0.status', 'draft')->where('orders.total', 1)->missing('suppliers.0.phone_e164'));
        $this->delete($path)->assertSessionHasNoErrors();
        $this->assertSoftDeleted($order);
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('orders.total', 0));
        $this->get($this->url.'?status=archived')->assertInertia(fn (Assert $page) => $page->where('orders.total', 1));
        $this->post($path.'/restore')->assertSessionHasNoErrors();
        $this->patch($path.'/cancel')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('purchase_orders', ['id' => $order->id, 'status' => 'cancelled', 'approved_by' => null, 'deleted_at' => null]);
        $logs = AuditLog::where('entity_type', 'purchase_order')->orderBy('id')->get();
        $this->assertEqualsCanonicalizing(array_map(fn ($name) => 'purchase_order.'.$name,
            ['created', 'updated', 'archived', 'restored', 'cancelled']), $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertSame($this->actor->id, $log->actor_id);
            $this->assertDatabaseHas('audit_log_changes', ['audit_log_id' => $log->id]);
        }
    }

    public function test_validation_and_unavailable_approval_and_terminal_states(): void
    {
        $order = $this->createOrder();
        $path = $this->url.'/'.$order->id;
        $this->post($this->url, ['po_no' => 'PO-01', ...self::DETAILS])->assertSessionHasErrors('po_no');
        $this->post($this->url, ['po_no' => str_repeat('a', 41), 'ordered_at' => '2026-02-31T12:30', 'currency_code' => 'AFN'])
            ->assertSessionHasErrors(['po_no', 'ordered_at']);
        $this->put($path, [...self::DETAILS, 'po_no' => 'B', 'branch_id' => 1, 'status' => 'received', 'approved_by' => $this->actor->id])
            ->assertSessionHasErrors(['po_no', 'branch_id', 'status', 'approved_by']);
        $this->patch($path.'/approve')->assertSessionHasErrors('status');
        $this->patch($path.'/cancel', ['status' => 'approved'])->assertSessionHasErrors('status');
        $this->assertDatabaseHas('purchase_orders', ['status' => 'draft', 'approved_by' => null]);
        $this->patch($path.'/cancel')->assertSessionHasNoErrors();
        $this->patch($path.'/cancel')->assertSessionHasErrors('status');
        $this->patch($path.'/approve')->assertSessionHasErrors('status');
        $this->delete($path)->assertSessionHasErrors('status');
        $this->put($path, self::DETAILS)->assertSessionHasErrors('status');
        $this->assertSame(2, AuditLog::where('entity_type', 'purchase_order')->count());
    }

    public function test_archive_and_restore_protection_and_reference_checks(): void
    {
        $supplier = Supplier::factory()->create(['clinic_id' => 50]);
        $order = $this->createOrder($supplier->id);
        $path = $this->url.'/'.$order->id;
        config(['purchase_orders.held_ids.50' => [$order->id]]);
        $this->delete($path)->assertSessionHasErrors('status');
        config(['purchase_orders.held_ids.50' => []]);
        $this->delete($path)->assertSessionHasNoErrors();
        $this->post($this->url, ['po_no' => 'PO-01', ...self::DETAILS])->assertSessionHasErrors('po_no');
        $this->put($path, self::DETAILS)->assertNotFound();
        config(['purchase_orders.protected_codes.50' => ['PO-01']]);
        $this->post($path.'/restore')->assertSessionHasErrors('status');
        config(['purchase_orders.protected_codes.50' => []]);
        DB::table('suppliers')->where('id', $supplier->id)->update(['status' => 'inactive']);
        $this->post($path.'/restore')->assertSessionHasErrors('supplier_id');
        $this->assertSoftDeleted($order);
    }

    public function test_other_clinic_and_unassigned_branch_cannot_read_or_change_orders(): void
    {
        $this->ensureClinic(51);
        $supplier = Supplier::factory()->create(['clinic_id' => 51]);
        $this->post($this->url, ['po_no' => 'INVALID', ...self::DETAILS, 'supplier_id' => $supplier->id])->assertSessionHasErrors('supplier_id');
        $order = $this->createOrder();
        $this->put($this->url.'/'.$order->id, [...self::DETAILS, 'supplier_id' => $supplier->id])->assertSessionHasErrors('supplier_id');
        foreach ([50, 51] as $clinic) {
            $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => 'OTHER', 'name' => 'Other', 'status' => 'draft']);
            $other = PurchaseOrder::factory()->create(['clinic_id' => $clinic, 'branch_id' => $branch, 'po_no' => 'OTHER-'.$clinic]);
            $url = "/clinics/{$clinic}/branches/{$branch}/purchase-orders";
            $this->get($url)->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('orders'));
            $this->put($url.'/'.$other->id, self::DETAILS)->assertForbidden();
            $this->put($this->url.'/'.$other->id, self::DETAILS)->assertNotFound();
            $this->patch($this->url.'/'.$other->id.'/cancel')->assertNotFound();
            $this->delete($this->url.'/'.$other->id)->assertNotFound();
        }
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('orders.total', 1)->has('suppliers', 0));
        $this->actingAs(User::factory()->create(['scope' => 'clinic']));
        $this->get($this->url)->assertForbidden();
        $this->post($this->url, self::DETAILS)->assertForbidden();
    }

    public function test_action_grants_are_separate_and_require_view(): void
    {
        $order = $this->createOrder();
        $path = $this->url.'/'.$order->id;
        $this->delete($path)->assertSessionHasNoErrors();
        DB::table('role_permissions')->whereIn('permission_id', Permission::whereIn('code', [
            Permission::RESTORE_PURCHASE_ORDERS, Permission::CREATE_PURCHASE_ORDERS,
        ])->select('id'))->delete();
        $this->post($path.'/restore')->assertForbidden();
        $this->post($this->url, self::DETAILS)->assertForbidden();
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('abilities.restore', false));
        DB::table('role_permissions')->where('permission_id', Permission::where('code', Permission::VIEW_PURCHASE_ORDERS)->value('id'))->delete();
        $this->get($this->url)->assertForbidden();
        $this->patch($path.'/cancel')->assertForbidden();
    }

    public function test_constraints_and_audit_failure_rollback(): void
    {
        $order = $this->createOrder();
        $this->ensureClinic(51);
        $supplier = Supplier::factory()->create(['clinic_id' => 51]);
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'OTHER', 'name' => 'Other', 'status' => 'draft']);
        $data = $order->getAttributes();
        unset($data['id']);
        foreach ([['po_no' => 'PO-01'], ['branch_id' => $branch], ['supplier_id' => $supplier->id], ['status' => 'bogus'],
            ['status' => 'approved', 'approved_by' => $this->actor->id], ['po_no' => ' '], ['currency_code' => 'ZZZ']] as $invalid) {
            try {
                DB::table('purchase_orders')->insert([...$data, 'po_no' => 'NEW', ...$invalid]);
                $this->fail('Invalid order inserted');
            } catch (QueryException) {
                $this->assertDatabaseCount('purchase_orders', 1);
            }
        }
        try {
            $order->forceDelete();
            $this->fail('Hard delete allowed');
        } catch (QueryException) {
            $this->assertDatabaseCount('purchase_orders', 1);
        }
        DB::statement("CREATE TRIGGER reject_po_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'purchase_order'
            BEGIN SELECT RAISE(ABORT, 'audit failed'); END");
        $this->withoutExceptionHandling();
        try {
            $this->patch($this->url.'/'.$order->id.'/cancel');
            $this->fail('Expected audit failure');
        } catch (QueryException $error) {
            $this->assertStringContainsString('audit failed', $error->getMessage());
            $this->assertDatabaseHas('purchase_orders', ['id' => $order->id, 'status' => 'draft']);
        }
    }

    public function test_seed_search_sort_pagination_and_filter(): void
    {
        $this->seed(PurchaseOrderSeeder::class);
        $this->seed(PurchaseOrderSeeder::class);
        $this->assertDatabaseCount('purchase_orders', 1);
        foreach (range(1, 26) as $number) {
            PurchaseOrder::factory()->create(['clinic_id' => 50, 'branch_id' => $this->branch, 'po_no' => sprintf('REF-%02d', $number)]);
        }
        $this->get($this->url.'?q=ref-&sort=po_no&dir=asc&page=2&status=draft')->assertInertia(fn (Assert $page) => $page
            ->where('orders.total', 26)->where('orders.data.0.po_no', 'REF-26'));
        $this->get($this->url.'?status=cancelled')->assertInertia(fn (Assert $page) => $page->where('orders.total', 0));
    }

    public function test_drafts_remain_editable_but_lines_and_approval_are_unavailable_without_the_items_table(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $lines = require database_path('migrations/inventory/2026_12_29_150000_create_purchase_order_items_table.php');
        $lines->down();
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('purchase_order_items'));
        DB::table('currencies')->insert(['code' => 'USD', 'english_name' => 'Dollar', 'minor_units' => 2, 'is_active' => true]);
        $order = $this->createOrder();
        $path = $this->url.'/'.$order->id;

        $this->put($path, ['currency_code' => 'USD', 'ordered_at' => '2026-12-30T09:15'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get($this->url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('abilities.update', true)->where('abilities.lines', false)->where('abilities.approve', false)
            ->where('orders.data.0.has_lines', false)->where('orders.data.0.currency_code', 'USD')
            ->where('orders.data.0.ordered_at', '2026-12-30T09:15:00'));
        $this->get($path.'/items')->assertForbidden();
        $this->patch($path.'/approve')->assertForbidden();
        $this->assertDatabaseHas('purchase_orders', ['id' => $order->id, 'status' => 'draft', 'approved_by' => null]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'purchase_order.approved']);
        $this->assertTrue(app(AuditTrail::class)->verify(AuditLog::where('action', 'purchase_order.updated')->sole()));

        $lines->up();
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page
            ->where('abilities.lines', true)->where('abilities.approve', true)->where('orders.data.0.has_lines', false));
        $this->patch($path.'/approve')->assertSessionHasErrors('status');
    }

    public function test_migration_rolls_back_and_reapplies_on_in_memory_sqlite(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $migration = require database_path('migrations/inventory/2026_12_29_140000_create_purchase_orders_table.php');
        $lines = require database_path('migrations/inventory/2026_12_29_150000_create_purchase_order_items_table.php');
        $receipts = require database_path('migrations/inventory/2026_12_29_170000_create_goods_receipts_table.php');
        $receipts->down();
        $lines->down();
        $migration->down();
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('purchase_orders'));
        $migration->up();
        $lines->up();
        $receipts->up();
        $this->assertSame(['id', 'clinic_id', 'branch_id', 'supplier_id', 'po_no', 'ordered_at', 'currency_code',
            'status', 'approved_by', 'created_at', 'deleted_at'], DB::getSchemaBuilder()->getColumnListing('purchase_orders'));
        $this->createOrder();
        $this->assertSame([], DB::select('PRAGMA foreign_key_check(purchase_orders)'));
    }

    public function test_number_scope_and_direct_update_guards(): void
    {
        $order = $this->createOrder();
        $this->ensureClinic(51);
        foreach ([51, 50] as $clinic) {
            $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => 'EXTRA', 'name' => 'Extra', 'status' => 'draft']);
            if ($clinic === 51) {
                PurchaseOrder::factory()->create(['clinic_id' => $clinic, 'branch_id' => $branch, 'po_no' => 'PO-01']);
            } else {
                $this->assertDatabaseCount('purchase_orders', 2);
                try {
                    PurchaseOrder::factory()->create(['clinic_id' => $clinic, 'branch_id' => $branch, 'po_no' => 'PO-01']);
                    $this->fail('A second branch reused the number');
                } catch (QueryException) {
                    $this->assertDatabaseCount('purchase_orders', 2);
                }
            }
        }
        foreach ([['po_no' => 'CHANGED'], ['status' => 'approved', 'approved_by' => $this->actor->id],
            ['status' => 'partly_received', 'approved_by' => $this->actor->id], ['status' => 'received']] as $invalid) {
            try {
                DB::table('purchase_orders')->where('id', $order->id)->update($invalid);
                $this->fail('Direct change allowed');
            } catch (QueryException) {
                $this->assertDatabaseHas('purchase_orders', ['id' => $order->id, 'po_no' => 'PO-01', 'status' => 'draft']);
            }
        }
    }
}
