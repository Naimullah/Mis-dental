<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\InventoryCategory;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryReorderPolicy;
use App\Models\Inventory\MeasurementUnit;
use App\Models\Inventory\StockLocation;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Inventory\InventoryReorderPolicySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class InventoryReorderPolicyTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const TABLE = 'inventory_reorder_policies';

    private User $actor;

    private int $branch;

    private string $url;

    private InventoryItem $item;

    private StockLocation $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->actingAs($this->actor);
        $this->branch = DB::table('clinic_branches')->where('clinic_id', 50)->value('id');
        $this->url = "/clinics/50/branches/{$this->branch}/inventory-reorder-policies";
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach ([Permission::VIEW_INVENTORY_REORDER_POLICIES, Permission::CREATE_INVENTORY_REORDER_POLICIES,
            Permission::UPDATE_INVENTORY_REORDER_POLICIES, Permission::VIEW_STOCK_LOCATIONS, Permission::UPDATE_STOCK_LOCATIONS,
            Permission::VIEW_INVENTORY_ITEMS, Permission::UPDATE_INVENTORY_ITEMS] as $permission) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role,
                'permission_id' => DB::table('permissions')->where('code', $permission)->value('id')]);
        }
        MeasurementUnit::factory()->create(['code' => 'ml', 'precision' => 6]);
        MeasurementUnit::factory()->create(['code' => 'pcs', 'precision' => 0]);
        $this->item = $this->itemFor(50);
        $this->location = StockLocation::factory()->forBranch(50, $this->branch)->create(['code' => 'MAIN', 'name' => 'Main store']);
    }

    private function itemFor(int $clinic): InventoryItem
    {
        $category = InventoryCategory::factory()->create(['clinic_id' => $clinic]);

        return InventoryItem::factory()->create(['clinic_id' => $clinic, 'category_id' => $category->id,
            'sku' => 'GEL', 'name' => 'Dental gel', 'base_unit_code' => 'ml']);
    }

    private function input(array $changes = []): array
    {
        return ['item_id' => $this->item->id, 'stock_location_id' => $this->location->id,
            'minimum_quantity' => '0', 'reorder_quantity' => '12.3456', ...$changes];
    }

    private function createPolicy(): string
    {
        $this->post($this->url, $this->input())->assertRedirect()->assertSessionHasNoErrors();

        return $this->url.'/'.InventoryReorderPolicy::where('clinic_id', 50)->sole()->id;
    }

    public function test_create_update_and_signed_changes(): void
    {
        $url = $this->createPolicy();
        $policy = InventoryReorderPolicy::sole();
        $this->assertSame(['0.0000', '12.3456', true], [$policy->minimum_quantity, $policy->reorder_quantity, $policy->is_active]);
        $changes = ['minimum_quantity' => '1.5', 'reorder_quantity' => '10'];
        $this->put($url, $changes)->assertSessionHasNoErrors();
        $this->put($url, $changes)->assertSessionHasNoErrors();
        $this->assertDatabaseHas(self::TABLE, $changes);
        $logs = AuditLog::where('entity_type', 'inventory_reorder_policy')->get();
        $this->assertEqualsCanonicalizing(['clinic.reorder_policy_created', 'clinic.reorder_policy_updated'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame([50, $this->actor->id, (string) $policy->id], [$log->clinic_id, (int) $log->actor_id, $log->entity_id]);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'reorder_quantity', 'old_value' => '12.3456', 'new_value' => '10.0000']);
    }

    public function test_quantities_unit_precision_and_immutable_parent_validation(): void
    {
        foreach (['-1', '0.00001', '1e3', '100000000000000', '99999999999999.9999'] as $value) {
            $this->post($this->url, $this->input(['minimum_quantity' => $value]))->assertSessionHasErrors('minimum_quantity');
        }
        foreach (['0', '-0.01', '0.0000'] as $value) {
            $this->post($this->url, $this->input(['reorder_quantity' => $value]))->assertSessionHasErrors('reorder_quantity');
        }
        $this->post($this->url, $this->input(['clinic_id' => 51, 'is_active' => false]))->assertSessionHasErrors(['clinic_id', 'is_active']);
        $this->item->update(['base_unit_code' => 'pcs']);
        $this->post($this->url, $this->input())->assertSessionHasErrors('reorder_quantity');
        $this->post($this->url, $this->input(['reorder_quantity' => '1.0000']))->assertSessionHasNoErrors();
        $this->put($this->url.'/'.InventoryReorderPolicy::sole()->id, $this->input())->assertSessionHasErrors(['item_id', 'stock_location_id']);
        $this->assertDatabaseCount(self::TABLE, 1);
    }

    public function test_cross_clinic_and_cross_branch_links_reads_and_mutations_are_rejected(): void
    {
        $this->ensureClinic(51);
        $foreignItem = $this->itemFor(51);
        $this->post($this->url, $this->input(['item_id' => $foreignItem->id]))->assertSessionHasErrors('item_id');
        foreach ([50, 51] as $clinic) {
            $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => $clinic, 'code' => 'OTHER', 'name' => 'Other', 'status' => 'draft']);
            $location = StockLocation::factory()->forBranch($clinic, $branch)->create();
            $this->post($this->url, $this->input(['stock_location_id' => $location->id]))->assertSessionHasErrors('stock_location_id');
            $other = InventoryReorderPolicy::factory()->create(['clinic_id' => $clinic,
                'item_id' => $clinic === 50 ? $this->item->id : $foreignItem->id, 'stock_location_id' => $location->id]);
            $url = $this->url.'/'.$other->id;
            $this->get($this->url.'?q=gel')->assertInertia(fn (Assert $page) => $page->where('policies.total', 0));
            $this->put($url, ['minimum_quantity' => '4', 'reorder_quantity' => '8'])->assertNotFound();
            $this->patch($url.'/deactivate')->assertNotFound();
            $this->delete($url)->assertNotFound();
            $other->is_active = false;
            $other->save();
            $other->delete();
            $this->post($url.'/restore')->assertNotFound();
            $this->get("/clinics/{$clinic}/branches/{$branch}/inventory-reorder-policies")->assertForbidden();
        }
        $this->get($this->url.'?status=archived')->assertInertia(fn (Assert $page) => $page
            ->where('policies.total', 0)->has('items', 1)->has('locations', 1));
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'inventory_reorder_policy']);
    }

    public function test_another_clinic_cannot_read_or_change_a_current_policy(): void
    {
        $url = $this->createPolicy();
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $outsider = User::factory()->create(['scope' => 'clinic']);
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'OTHER', 'name' => 'Other', 'status' => 'draft']);
        $membership = DB::table('user_branch_memberships')->insertGetId([
            'clinic_id' => 51, 'branch_id' => $branch, 'user_id' => $outsider->id,
            'status' => 'active', 'starts_at' => now()->utc()->subDay()->format('Y-m-d H:i:s'), 'is_primary' => true,
        ]);
        DB::table('user_branch_roles')->insert([
            'membership_id' => $membership, 'assigned_by' => User::factory()->create(['scope' => 'platform'])->id,
            'assigned_at' => now(), 'role_id' => DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id'),
        ]);
        $this->actingAs($outsider);
        $this->get($this->url)->assertForbidden();
        $this->put($url, ['minimum_quantity' => '2', 'reorder_quantity' => '3'])->assertForbidden();
        $this->patch($url.'/deactivate')->assertForbidden();
        $this->delete($url)->assertForbidden();
        $this->assertDatabaseHas(self::TABLE, ['clinic_id' => 50, 'minimum_quantity' => 0, 'is_active' => true, 'deleted_at' => null]);
    }

    public function test_view_only_and_default_denial(): void
    {
        $url = $this->createPolicy();
        foreach ([Permission::CREATE_INVENTORY_REORDER_POLICIES, Permission::UPDATE_INVENTORY_REORDER_POLICIES] as $code) {
            DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', $code)->value('id'))->delete();
        }
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->component('clinic/inventory-reorder-policies/index')
            ->where('clinicContext.inventoryReorderPolicies', true)->where('abilities.update', false)->has('items', 0)->has('locations', 0));
        $this->post($this->url, [])->assertForbidden();
        $this->put($url, [])->assertForbidden();
        $this->patch($url.'/deactivate')->assertForbidden();
        $this->delete($url)->assertForbidden();
        $this->post($url.'/restore')->assertForbidden();
        DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', Permission::VIEW_INVENTORY_REORDER_POLICIES)->value('id'))->delete();
        $this->get($this->url)->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('policies'));
        $this->actingAs(User::factory()->create(['scope' => 'platform']))->get($this->url)->assertForbidden();
    }

    public function test_lifecycle_conflicts_holds_and_inactive_references(): void
    {
        $this->item->forceFill(['is_active' => false])->save();
        $this->post($this->url, $this->input())->assertSessionHasErrors('item_id');
        $this->item->forceFill(['is_active' => true])->save();
        $url = $this->createPolicy();
        $this->delete($url)->assertSessionHasErrors('status');
        $this->patch($url.'/deactivate')->assertSessionHasNoErrors();
        $this->patch($url.'/deactivate')->assertSessionHasErrors('status');
        foreach (['held_ids' => [InventoryReorderPolicy::sole()->id], 'protected_skus.50' => ['GEL'], 'protected_location_codes.50' => ['MAIN']] as $key => $values) {
            config(['inventory_reorder_policies.'.$key => $values]);
            $this->delete($url)->assertSessionHasErrors('status');
            config(['inventory_reorder_policies.'.$key => []]);
        }
        $this->delete($url)->assertSessionHasNoErrors();
        $this->assertSoftDeleted(self::TABLE, ['item_id' => $this->item->id]);
        $this->post($this->url, $this->input())->assertSessionHasErrors('stock_location_id');
        $this->location->status = 'inactive';
        $this->location->save();
        $this->post($url.'/restore')->assertSessionHasErrors('stock_location_id');
        $this->location->status = 'active';
        $this->location->save();
        $this->post($url.'/restore')->assertSessionHasNoErrors();
        $this->assertDatabaseHas(self::TABLE, ['deleted_at' => null, 'is_active' => false]);
        $this->item->forceFill(['is_active' => false])->save();
        $this->patch($url.'/activate')->assertSessionHasErrors('item_id');
        $this->item->forceFill(['is_active' => true])->save();
        $this->patch($url.'/activate')->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing(array_map(fn ($verb) => 'clinic.reorder_policy_'.$verb,
            ['created', 'deactivated', 'archived', 'restored', 'activated']),
            AuditLog::where('entity_type', 'inventory_reorder_policy')->pluck('action')->all());
    }

    public function test_item_and_location_archive_and_unit_change_guards(): void
    {
        $url = $this->createPolicy();
        $item = '/clinic/50/inventory-items/'.$this->item->id;
        $location = "/clinics/50/branches/{$this->branch}/stock-locations/".$this->location->id;
        $this->patch($location.'/deactivate')->assertSessionHasNoErrors();
        $this->delete($location)->assertSessionHasErrors('status');
        $this->delete($item)->assertSessionHasErrors('item');
        $this->patch($url.'/deactivate')->assertSessionHasNoErrors();
        $this->delete($url)->assertSessionHasNoErrors();
        $this->put($item, [...$this->item->only(InventoryItem::EDITABLE), 'base_unit_code' => 'pcs'])->assertSessionHasErrors('base_unit_code');
        $this->delete($location)->assertSessionHasNoErrors();
        $this->delete($item)->assertSessionHasNoErrors();
        $this->post($url.'/restore')->assertSessionHasErrors('item_id');
    }

    public function test_search_sort_filter_and_pagination(): void
    {
        foreach (range(1, 26) as $i) {
            $item = InventoryItem::factory()->create(['clinic_id' => 50, 'category_id' => $this->item->category_id,
                'base_unit_code' => 'ml', 'sku' => sprintf('SKU-%02d', $i), 'name' => $i === 26 ? '100% cotton' : 'Dental']);
            InventoryReorderPolicy::factory()->create(['clinic_id' => 50, 'item_id' => $item->id, 'stock_location_id' => $this->location->id,
                'minimum_quantity' => $i, 'is_active' => $i !== 26]);
        }
        $this->get($this->url.'?q=main&page=2')->assertInertia(fn (Assert $page) => $page->where('policies.total', 26)->has('policies.data', 1));
        foreach (['q=sku-26', 'q=%25', 'status=inactive', 'sort=minimum_quantity&dir=desc'] as $query) {
            $this->get($this->url.'?'.$query)->assertInertia(fn (Assert $page) => $page->where('policies.data.0.sku', 'SKU-26'));
        }
    }

    public function test_database_constraints_and_audit_rollback(): void
    {
        $this->ensureClinic(51);
        $other = $this->itemFor(51);
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'OTHER', 'name' => 'Other', 'status' => 'draft']);
        $location = StockLocation::factory()->forBranch(51, $branch)->create();
        foreach (['item_id' => $other->id, 'stock_location_id' => $location->id, 'minimum_quantity' => -1,
            'reorder_quantity' => 0, 'is_active' => 2, 'deleted_at' => now()] as $key => $value) {
            try {
                DB::table(self::TABLE)->insert(['clinic_id' => 50, ...$this->input([$key => $value])]);
                $this->fail("Invalid {$key} accepted");
            } catch (QueryException) {
                $this->assertDatabaseCount(self::TABLE, 0);
            }
        }
        $this->createPolicy();
        foreach ([
            fn () => DB::table(self::TABLE)->insert(['clinic_id' => 50, ...$this->input()]),
            fn () => DB::table(self::TABLE)->update(['id' => 200]),
            fn () => DB::table(self::TABLE)->update(['reorder_quantity' => '1.00001']),
            fn () => DB::table(self::TABLE)->delete(),
        ] as $write) {
            try {
                $write();
                $this->fail('Invalid direct write accepted');
            } catch (QueryException) {
                $this->assertDatabaseCount(self::TABLE, 1);
            }
        }
        DB::unprepared("CREATE TRIGGER stop_policy_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'inventory_reorder_policy' BEGIN SELECT RAISE(ABORT, 'test'); END");
        $this->patch($this->url.'/'.InventoryReorderPolicy::sole()->id.'/deactivate')->assertServerError();
        $this->assertDatabaseHas(self::TABLE, ['is_active' => true]);
    }

    public function test_demo_seed_is_idempotent(): void
    {
        $this->seed(InventoryReorderPolicySeeder::class);
        $this->seed(InventoryReorderPolicySeeder::class);
        $this->assertDatabaseCount(self::TABLE, 1);
        $this->assertDatabaseHas('audit_logs', ['clinic_id' => 50, 'action' => 'clinic.reorder_policy_seeded']);
    }

    public function test_item_translation_is_visible_in_search_results_and_choices_only_with_permission(): void
    {
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', Permission::VIEW_INVENTORY_ITEM_TRANSLATIONS)->value('id')]);
        $this->createPolicy();
        $id = $this->item->id;
        $url = $this->url.'?sort=item&q=Local';
        $list = 'policies';
        DB::table('inventory_item_translations')->insert(['clinic_id' => 50, 'item_id' => $id, 'locale_code' => 'en', 'display_name' => 'Local item']);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where($list.'.data.0.item_name', 'Local item')->where('items.0.name', 'Local item'));
        DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', Permission::VIEW_INVENTORY_ITEM_TRANSLATIONS)->value('id'))->delete();
        $this->get($url)->assertInertia(fn (Assert $page) => $page->has($list.'.data', 0)->where('items.0.name', 'Dental gel'));
    }
}
