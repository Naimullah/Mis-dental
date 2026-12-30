<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Clinics\Clinic;
use App\Models\Finance\InventoryCategory;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryLot;
use App\Models\Inventory\MeasurementUnit;
use App\Models\Inventory\StockLocation;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Inventory\InventoryLots;
use Database\Seeders\Inventory\InventoryLotSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class InventoryLotTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/inventory-lots';

    private User $actor;

    private InventoryItem $item;

    private StockLocation $location;

    private int $role;

    private int $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-02-01 12:00:00', 'UTC'));
        $this->actor = $this->clinicUiAdmin();
        $this->actingAs($this->actor);
        $this->role = DB::table('roles')->where('code', 'clinic_admin')->value('id');
        foreach (Permission::where('code', 'like', 'clinic.inventory_lots.%')->pluck('id') as $id) {
            DB::table('role_permissions')->insert(['role_id' => $this->role, 'permission_id' => $id]);
        }
        MeasurementUnit::factory()->create(['code' => 'pcs', 'precision' => 0]);
        $this->item = $this->itemFor(50);
        $this->branch = DB::table('clinic_branches')->where('clinic_id', 50)->value('id');
        $this->location = StockLocation::factory()->forBranch(50, $this->branch)->create(['code' => 'MAIN', 'name' => 'Main store']);
    }

    private function itemFor(int $clinic): InventoryItem
    {
        return InventoryItem::factory()->create(['clinic_id' => $clinic, 'category_id' => InventoryCategory::factory()->create(['clinic_id' => $clinic])->id,
            'sku' => 'GLOVE-M', 'base_unit_code' => 'pcs', 'lot_tracking' => true, 'expiry_tracking' => true]);
    }

    /** @return array<string,mixed> */
    private function input(): array
    {
        return ['item_id' => $this->item->id, 'lot_code' => ' Lot-001 ', 'manufacturer' => ' Test maker ',
            'received_on' => '2026-03-01', 'expiry_date' => '2027-01-03', 'location_ids' => [$this->location->id]];
    }

    private function createLot(): InventoryLot
    {
        $this->post(self::URL, $this->input())->assertRedirect()->assertSessionHasNoErrors();

        return InventoryLot::where('clinic_id', 50)->sole();
    }

    public function test_create_edit_and_location_changes_are_atomic_and_audited(): void
    {
        $lot = $this->createLot();
        $this->assertSame(['Lot-001', 'Test maker'], [$lot->lot_code, $lot->manufacturer]);
        $second = StockLocation::factory()->forBranch(50, $this->branch)->create(['code' => 'SECOND']);
        $edit = ['location_ids' => [$second->id, $this->location->id], 'manufacturer' => 'New maker'];
        $this->put(self::URL.'/'.$lot->id, $edit)->assertSessionHasNoErrors();
        $this->put(self::URL.'/'.$lot->id, $edit)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('inventory_lot_locations', 2);
        $this->assertSame('New maker', $lot->refresh()->manufacturer);
        $logs = AuditLog::where('entity_type', 'inventory_lot')->orderBy('id')->get();
        $this->assertSame(['clinic.inventory_lot_created', 'clinic.inventory_lot_updated'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame([50, $this->actor->id, (string) $lot->id], [$log->clinic_id, (int) $log->actor_id, $log->entity_id]);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertDatabaseHas('audit_log_changes', ['audit_log_id' => $log->id, 'field' => 'location_ids']);
        }
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'manufacturer', 'old_value' => 'Test maker', 'new_value' => 'New maker']);
        DB::unprepared("CREATE TRIGGER fail_lot_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type='inventory_lot' BEGIN SELECT RAISE(ABORT,'offline'); END");
        try {
            app(InventoryLots::class)->save($this->actor, Clinic::findOrFail(50), ['manufacturer' => 'Rollback', 'location_ids' => []], $lot->id);
            $this->fail('Missing audit accepted');
        } catch (QueryException $error) {
            $this->assertStringContainsString('offline', $error->getMessage());
        }
        $this->assertDatabaseCount('inventory_lot_locations', 2);
        $this->assertSame('New maker', $lot->refresh()->manufacturer);
    }

    public function test_validation_identity_and_tracking_rules(): void
    {
        foreach (['lot_code' => ['  ', str_repeat('a', 41)], 'manufacturer' => [str_repeat('z', 161)],
            'expiry_date' => [null, '2026-02-30'], 'received_on' => ['2027-01-04'], 'clinic_id' => [51], 'deleted_at' => ['2026-01-01'],
            'location_ids' => [[9999]]] as $key => $values) {
            foreach ($values as $value) {
                $this->post(self::URL, [$key => $value] + $this->input())->assertSessionHasErrors($key);
            }
        }
        $this->item->update(['lot_tracking' => false, 'expiry_tracking' => false]);
        $this->post(self::URL, $this->input())->assertSessionHasErrors('item_id');
        $this->item->update(['lot_tracking' => true]);
        $this->post(self::URL, ['expiry_date' => null] + $this->input())->assertSessionHasNoErrors();
        $lot = InventoryLot::sole();
        $this->post(self::URL, ['lot_code' => 'LOT-001'] + $this->input())->assertSessionHasErrors('lot_code');
        $this->put(self::URL.'/'.$lot->id, ['lot_code' => 'New', 'item_id' => 1])->assertSessionHasErrors(['lot_code', 'item_id']);
        foreach ([['expiry_tracking' => true], ['lot_tracking' => false], ['is_active' => false], ['deleted_at' => now()]] as $change) {
            $this->blocked(fn () => DB::table('inventory_items')->where('id', $lot->item_id)->update($change));
        }
        $this->blocked(fn () => DB::table('stock_locations')->where('id', $this->location->id)->update(['status' => 'inactive']));
        $this->blocked(fn () => DB::table('inventory_lots')->update(['lot_code' => 'NEW']));
        $this->blocked(fn () => DB::table('inventory_lots')->update(['expiry_date' => '2027-02-30']));
        $this->blocked(fn () => DB::table('inventory_lots')->delete());
    }

    public function test_tenant_scoping_and_denial_without_effective_view_or_write_grant(): void
    {
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $other = $this->itemFor(51);
        $foreign = InventoryLot::factory()->forItem($other)->create(['lot_code' => 'FOREIGN']);
        $this->post(self::URL, ['item_id' => $other->id] + $this->input())->assertSessionHasErrors('item_id');
        $this->blocked(fn () => DB::table('inventory_lots')->insert(['clinic_id' => 50, 'item_id' => $other->id, 'lot_code' => 'X', 'expiry_date' => '2028-01-01']));
        $this->blocked(fn () => DB::table('inventory_lot_locations')->insert(['clinic_id' => 50, 'lot_id' => $foreign->id, 'stock_location_id' => $this->location->id]));
        $lot = $this->createLot();
        $this->get(self::URL)->assertOk()->assertInertia(fn (Assert $p) => $p->component('clinic/inventory-lots/index')
            ->where('clinicContext.inventoryLots', true)->where('lots.total', 1)->where('lots.data.0.id', $lot->id)
            ->has('items', 1)->has('locations', 1)->where('lots.data.0.location_ids', [$this->location->id]));
        $this->get('/clinic/51/inventory-lots')->assertForbidden();
        $url = self::URL.'/'.$foreign->id;
        $this->put($url, ['manufacturer' => 'x'])->assertNotFound();
        $this->delete($url)->assertNotFound();
        $this->post($url.'/restore')->assertNotFound();
        $this->assertNull($foreign->refresh()->manufacturer);
        DB::table('role_permissions')->where('role_id', $this->role)
            ->whereIn('permission_id', Permission::where('code', 'like', 'clinic.inventory_lots.%')->where('code', '<>', Permission::VIEW_INVENTORY_LOTS)->select('id'))->delete();
        $this->get(self::URL)->assertOk();
        $this->post(self::URL, [])->assertForbidden();
        $this->put(self::URL.'/'.$lot->id, [])->assertForbidden();
        $this->delete(self::URL.'/'.$lot->id)->assertForbidden();
        $this->post(self::URL.'/'.$lot->id.'/restore')->assertForbidden();
        $this->actingAs(User::factory()->create(['scope' => 'clinic']))->get(self::URL)->assertForbidden()
            ->assertInertia(fn (Assert $p) => $p->component('errors/forbidden')->missing('lots'));
    }

    public function test_non_admin_roles_need_explicit_view_and_action_on_the_same_membership(): void
    {
        foreach (['dentist', 'receptionist'] as $roleCode) {
            $user = User::factory()->create(['scope' => 'clinic']);
            $role = DB::table('roles')->where('code', $roleCode)->where('scope', 'clinic')->value('id');
            $membership = DB::table('user_branch_memberships')->insertGetId([
                'clinic_id' => 50, 'branch_id' => $this->branch, 'user_id' => $user->id, 'status' => 'active',
                'starts_at' => now()->utc()->subDay()->format('Y-m-d H:i:s'),
            ]);
            DB::table('user_branch_roles')->insert(['role_id' => $role, 'membership_id' => $membership, 'assigned_by' => $this->actor->id]);
            $this->actingAs($user)->get(self::URL)->assertForbidden();
            $input = ['lot_code' => $roleCode] + $this->input();
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => Permission::where('code', Permission::CREATE_INVENTORY_LOTS)->value('id')]);
            $this->post(self::URL, $input)->assertForbidden();
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => Permission::where('code', Permission::VIEW_INVENTORY_LOTS)->value('id')]);
            $this->get(self::URL)->assertOk()->assertInertia(fn (Assert $p) => $p
                ->where('abilities.create', true)->where('abilities.update', false)->where('abilities.archive', false)->where('abilities.restore', false));
            $this->post(self::URL, $input)->assertRedirect()->assertSessionHasNoErrors();
            $this->assertDatabaseHas('inventory_lots', ['clinic_id' => 50, 'lot_code' => $roleCode]);
        }
    }

    public function test_code_conflicts_include_case_variants_but_allow_other_items(): void
    {
        $this->post(self::URL, ['lot_code' => 'Ä-01'] + $this->input())->assertSessionHasNoErrors();
        $this->post(self::URL, ['lot_code' => 'ä-01'] + $this->input())->assertSessionHasErrors('lot_code');
        $other = InventoryItem::factory()->create(['clinic_id' => 50, 'category_id' => $this->item->category_id,
            'base_unit_code' => 'pcs', 'lot_tracking' => true]);
        $this->post(self::URL, ['lot_code' => 'Ä-01', 'item_id' => $other->id] + $this->input())->assertSessionHasNoErrors();
        $this->assertDatabaseCount('inventory_lots', 2);
    }

    public function test_migration_rolls_back_only_lot_tables_and_their_parent_guards(): void
    {
        $migration = require database_path('migrations/inventory/2026_12_29_120000_create_inventory_lots_table.php');
        $usages = require database_path('migrations/inventory/2026_12_29_210000_create_treatment_material_usages_table.php');
        $usages->down();
        $migration->down();
        $schema = DB::connection()->getSchemaBuilder();
        $this->assertFalse($schema->hasTable('inventory_lot_locations'));
        $this->assertFalse($schema->hasTable('inventory_lots'));
        $this->assertDatabaseHas('inventory_items', ['id' => $this->item->id]);
        $this->assertDatabaseHas('stock_locations', ['id' => $this->location->id]);
        $migration->up();
        $usages->up();
        $this->createLot();
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_hidden_branch_assignments_cannot_be_read_added_or_removed(): void
    {
        $main = DB::table('clinic_branches')->where('id', $this->branch)->first();
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'name' => 'Other', 'code' => 'OTHER', 'status' => 'active', 'time_zone' => 'Asia/Kabul',
            'is_main_branch' => false, 'country_iso2' => 'AF', 'currency_code' => 'AFN', 'default_locale_code' => 'en', 'legal_entity_id' => $main->legal_entity_id]);
        $hidden = StockLocation::factory()->forBranch(50, $branch)->create(['code' => 'SECRET']);
        $this->post(self::URL, ['location_ids' => [$hidden->id]] + $this->input())->assertSessionHasErrors('location_ids');
        $lot = $this->createLot();
        DB::table('inventory_lot_locations')->insert(['clinic_id' => 50, 'lot_id' => $lot->id, 'stock_location_id' => $hidden->id]);
        $this->get(self::URL)->assertInertia(fn (Assert $p) => $p->has('locations', 1)->where('lots.data.0.location_ids', [$this->location->id])->where('lots.data.0.editable', false));
        $this->put(self::URL.'/'.$lot->id, ['location_ids' => []])->assertSessionHasErrors('location_ids');
        $this->assertDatabaseCount('inventory_lot_locations', 2);
    }

    public function test_expiry_uses_the_assigned_branch_day_and_requires_a_receipt_and_assignment(): void
    {
        $lot = $this->createLot();
        $use = fn () => app(InventoryLots::class)->requireUsable($this->actor, Clinic::findOrFail(50), $this->item->id, $lot->id, $this->location->id);
        $this->travelTo(now('UTC')->setDate(2027, 1, 3)->setTime(19, 29));
        $this->assertTrue($use()->is($lot));
        foreach ([['2027-01-03 19:30:00', 'expiry_date'], ['2026-02-28 04:00:00', 'received_on'], ['2026-12-01 00:00:00', 'location_ids']] as [$time,$field]) {
            $this->travelTo(Carbon::parse($time, 'UTC'));
            if ($field === 'location_ids') {
                $this->put(self::URL.'/'.$lot->id, ['location_ids' => []])->assertSessionHasNoErrors();
            }
            try {
                $use();
                $this->fail('Unavailable lot allowed');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->errors());
            }
        }
    }

    public function test_archive_holds_dependencies_and_restore_revalidation(): void
    {
        $lot = $this->createLot();
        $url = self::URL.'/'.$lot->id;
        $this->delete($url)->assertSessionHasErrors('lot');
        $this->put($url, ['location_ids' => []])->assertSessionHasNoErrors();
        foreach (['held_ids' => [$lot->id], 'protected_codes' => ['LOT-001']] as $key => $values) {
            config(["inventory_lots.$key.50" => $values]);
            $this->delete($url)->assertSessionHasErrors('lot');
            config(["inventory_lots.$key.50" => []]);
        }
        DB::statement('CREATE TABLE test_receipts (clinic_id BIGINT, source_lot BIGINT, FOREIGN KEY (clinic_id,source_lot) REFERENCES inventory_lots(clinic_id,id))');
        DB::table('test_receipts')->insert(['clinic_id' => 50, 'source_lot' => $lot->id]);
        $this->delete($url)->assertSessionHasErrors('lot');
        DB::table('test_receipts')->delete();
        $this->delete($url)->assertSessionHasNoErrors();
        $this->assertSoftDeleted($lot);
        $this->post(self::URL, $this->input())->assertSessionHasErrors('lot_code');
        $this->item->forceFill(['is_active' => false])->save();
        $this->post($url.'/restore')->assertSessionHasErrors('item_id');
        $this->item->forceFill(['is_active' => true])->save();
        $this->post($url.'/restore')->assertSessionHasNoErrors();
        $this->assertFalse($lot->refresh()->trashed());
        foreach (['archived', 'restored'] as $action) {
            $this->assertTrue(app(AuditTrail::class)->verify(AuditLog::where('action', 'clinic.inventory_lot_'.$action)->sole()));
        }
    }

    public function test_filter_sort_pagination_and_opt_in_seed(): void
    {
        $this->seed(InventoryLotSeeder::class);
        $this->seed(InventoryLotSeeder::class);
        $this->assertDatabaseCount('inventory_lots', 1);
        $this->createMoreLots();
        $page = $this->get(self::URL.'?q=test%25&sort=lot_code&dir=desc')->assertInertia(fn (Assert $p) => $p
            ->where('lots.total', 26)->has('lots.data', 25)->where('lots.data.0.lot_code', 'NUM-26'));
        $this->get($page->inertiaProps('lots.next_page_url'))->assertInertia(fn (Assert $p) => $p->where('lots.data.0.lot_code', 'NUM-01'));
        $this->get(self::URL.'?location='.$this->location->id)->assertInertia(fn (Assert $p) => $p->where('lots.total', 0));
    }

    private function createMoreLots(): void
    {
        foreach (range(1, 26) as $n) {
            InventoryLot::factory()->forItem($this->item)->create(['lot_code' => sprintf('NUM-%02d', $n), 'manufacturer' => 'Test%']);
        }
    }

    private function blocked(callable $write): void
    {
        try {
            $write();
            $this->fail('Invalid direct write accepted');
        } catch (QueryException $e) {
            $this->assertStringContainsString('constraint', strtolower($e->getMessage()));
        }
    }
}
