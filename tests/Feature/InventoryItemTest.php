<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\InventoryCategory;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\MeasurementUnit;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Inventory\MeasurementUnits;
use Database\Seeders\Finance\InventoryCategorySeeder;
use Database\Seeders\Inventory\InventoryItemSeeder;
use Database\Seeders\Reference\MeasurementUnitSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 123 inventory_items: clinic scope, sheet cases, audit, database guards and the gaps closed on 121 and 122. */
class InventoryItemTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/inventory-items';

    private User $actor;

    private int $category;

    private int $foreignCategory;

    private int $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->grant(Permission::VIEW_INVENTORY_ITEMS, Permission::CREATE_INVENTORY_ITEMS, Permission::UPDATE_INVENTORY_ITEMS,
            Permission::VIEW_INVENTORY_CATEGORIES, Permission::UPDATE_INVENTORY_CATEGORIES);
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        MeasurementUnit::factory()->create(['code' => 'pcs', 'name' => 'Piece']);
        MeasurementUnit::factory()->create(['code' => 'box', 'name' => 'Box']);
        $this->category = InventoryCategory::factory()->create(['clinic_id' => 50, 'code' => 'CONSUMABLES', 'name' => 'Consumables'])->id;
        $this->foreignCategory = InventoryCategory::factory()->create(['clinic_id' => 51, 'code' => 'CONSUMABLES'])->id;
        $this->foreign = $this->item(51, $this->foreignCategory, ['sku' => 'GLOVE', 'name' => 'Other clinic gloves']);
        $this->actingAs($this->actor);
    }

    private function grant(string ...$codes): void
    {
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach ($codes as $code) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
    }

    /** @param array<string, mixed> $override */
    private function item(int $clinic, int $category, array $override = []): int
    {
        $item = InventoryItem::factory()->make(['base_unit_code' => 'pcs', 'category_id' => $category, ...$override]);
        $item->forceFill(['clinic_id' => $clinic])->save();

        return $item->id;
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function input(array $override = [], bool $creating = true): array
    {
        $data = ['sku' => 'GLOVE', 'name' => 'Gloves', 'category_id' => $this->category, 'base_unit_code' => 'box',
            'lot_tracking' => true, 'expiry_tracking' => true, ...$override];
        if (! $creating) {
            unset($data['sku']);
        }

        return $data;
    }

    private function mine(): InventoryItem
    {
        return InventoryItem::withTrashed()->where('clinic_id', 50)->sole();
    }

    public function test_a_valid_create_and_update_succeed_and_are_audited(): void
    {
        $this->post(self::URL, $this->input(['sku' => ' glove ', 'name' => '  Gloves ']))->assertSessionHasNoErrors();
        $item = $this->mine();
        $this->assertSame(['GLOVE', 'Gloves', 'box', true, true, true], [$item->sku, $item->name, $item->base_unit_code, $item->lot_tracking, $item->expiry_tracking, $item->is_active]);
        $url = self::URL.'/'.$item->id;
        $change = $this->input(['name' => 'Gloves M', 'expiry_tracking' => false], creating: false);
        $this->put($url, $change)->assertSessionHasNoErrors();
        $this->put($url, $change)->assertSessionHasNoErrors();
        $this->patch($url.'/status', ['is_active' => false])->assertSessionHasNoErrors();
        $this->patch($url.'/status', ['is_active' => true])->assertSessionHasNoErrors();
        $this->delete($url)->assertSessionHasNoErrors();
        $this->assertNotNull($this->mine()->deleted_at);
        $this->post($url.'/restore')->assertSessionHasNoErrors();
        $this->assertNull($this->mine()->deleted_at);

        $logs = AuditLog::where('entity_type', 'inventory_item')->get();
        $this->assertEqualsCanonicalizing(array_map(fn (string $event) => "clinic.inventory_item_{$event}",
            ['created', 'updated', 'deactivated', 'activated', 'archived', 'restored']), $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame([$this->actor->id, 50], [(int) $log->actor_id, $log->clinic_id]);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_duplicate_sku_and_bad_input_are_rejected(): void
    {
        foreach (['sku' => 'BAD SKU', 'name' => "bad\u{202E}", 'category_id' => 999999, 'base_unit_code' => 'zz', 'lot_tracking' => 'maybe'] as $field => $value) {
            $this->post(self::URL, $this->input([$field => $value]))->assertSessionHasErrors($field);
        }
        $this->post(self::URL, $this->input(['lot_tracking' => false]))->assertSessionHasErrors('expiry_tracking');
        $this->post(self::URL, $this->input(['clinic_id' => 51, 'is_active' => false]))->assertSessionHasErrors(['clinic_id', 'is_active']);
        $this->assertDatabaseCount('inventory_items', 1);

        // Another clinic's SKU is no obstacle; the same clinic's is, even once archived.
        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();
        $this->post(self::URL, $this->input(['sku' => 'glove']))->assertSessionHasErrors('sku');
        $this->delete(self::URL.'/'.$this->mine()->id);
        $this->post(self::URL, $this->input())->assertSessionHasErrors('sku');
        $this->put(self::URL.'/'.$this->mine()->id, $this->input())->assertSessionHasErrors('sku');
    }

    public function test_another_clinics_records_cannot_be_linked_read_or_changed(): void
    {
        $this->post(self::URL, $this->input(['category_id' => $this->foreignCategory]))->assertSessionHasErrors('category_id');
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->has('items.data', 0)->has('categories', 1));
        $url = self::URL.'/'.$this->foreign;
        $this->put($url, $this->input(creating: false))->assertNotFound();
        $this->patch($url.'/status', ['is_active' => false])->assertNotFound();
        $this->delete($url)->assertNotFound();
        $this->post($url.'/restore')->assertNotFound();
        $this->get('/clinic/51/inventory-items')->assertForbidden()
            ->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('items'));
        $this->post('/clinic/51/inventory-items', $this->input(['category_id' => $this->foreignCategory, 'sku' => 'X']))->assertForbidden();
        $this->assertDatabaseHas('inventory_items', ['id' => $this->foreign, 'name' => 'Other clinic gloves', 'is_active' => true, 'deleted_at' => null]);
        $this->assertDatabaseCount('inventory_items', 1);
    }

    public function test_permissions_default_deny_and_view_cannot_change(): void
    {
        $id = $this->item(50, $this->category);
        foreach ([Permission::CREATE_INVENTORY_ITEMS, Permission::UPDATE_INVENTORY_ITEMS] as $code) {
            DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', $code)->value('id'))->delete();
        }
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('abilities', ['view' => true, 'create' => false, 'update' => false])->where('clinicContext.inventoryItems', true));
        $this->post(self::URL, $this->input())->assertForbidden();
        $this->put(self::URL.'/'.$id, $this->input(creating: false))->assertForbidden();
        $this->delete(self::URL.'/'.$id)->assertForbidden();
        DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', Permission::VIEW_INVENTORY_ITEMS)->value('id'))->delete();
        $this->get(self::URL)->assertForbidden();
        $this->actingAs(User::factory()->create(['scope' => 'platform']))->get(self::URL)->assertForbidden();
        auth()->logout();
        $this->get(self::URL)->assertRedirect(route('login'));
    }

    public function test_listing_searches_filters_sorts_and_paginates(): void
    {
        foreach (range(1, 26) as $number) {
            $this->item(50, $this->category, ['sku' => sprintf('S-%02d', $number), 'name' => sprintf('Item %02d', $number)]);
        }
        DB::table('inventory_items')->where('clinic_id', 50)->where('sku', 'S-26')
            ->update(['name' => '100% cotton', 'base_unit_code' => 'box', 'lot_tracking' => true, 'is_active' => false]);

        $this->get(self::URL.'?page=2')->assertInertia(fn (Assert $page) => $page->where('items.total', 26)->has('items.data', 1));
        $this->get(self::URL.'?q=s-07')->assertInertia(fn (Assert $page) => $page->where('items.total', 1));
        $this->get(self::URL.'?q=%25')->assertInertia(fn (Assert $page) => $page->where('items.total', 1));
        $this->get(self::URL."?category={$this->category}&unit=box&lot=yes&status=inactive")->assertInertia(fn (Assert $page) => $page
            ->where('items.total', 1)->where('items.data.0.unit_name', 'Box')->where('items.data.0.category_name', 'Consumables'));
        $this->get(self::URL.'?sort=sku&dir=desc')->assertInertia(fn (Assert $page) => $page->where('items.data.0.sku', 'S-26'));
        $this->get(self::URL.'?sort=id;x&status=archived')->assertInertia(fn (Assert $page) => $page->where('filters.sort', 'name')->where('items.total', 0));
    }

    public function test_used_units_and_categories_are_protected(): void
    {
        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();
        $categories = '/clinic/50/inventory-categories/'.$this->category;
        $this->delete($categories)->assertSessionHasErrors('category');

        $units = app(MeasurementUnits::class);
        foreach ([fn () => $units->setArchived('box', true), fn () => $units->update('box', ['name' => 'Box', 'dimension' => 'mass', 'precision' => 0])] as $change) {
            try {
                $change();
                $this->fail('A unit in use was changed.');
            } catch (ValidationException) {
                $this->assertDatabaseHas('measurement_units', ['code' => 'box', 'dimension' => 'count', 'deleted_at' => null]);
            }
        }
        $units->update('box', ['name' => 'Carton', 'dimension' => 'count', 'precision' => 0]);

        // Once the item is archived the category may go; restoring the item then waits for it.
        $item = self::URL.'/'.$this->mine()->id;
        $this->delete($item)->assertSessionHasNoErrors();
        $this->delete($categories)->assertSessionHasNoErrors();
        $this->post($item.'/restore')->assertSessionHasErrors('item');
        $this->post(self::URL, $this->input(['sku' => 'NEW']))->assertSessionHasErrors('category_id');
    }

    public function test_the_database_guards_items_and_an_audit_failure_rolls_back(): void
    {
        $id = $this->item(50, $this->category, ['sku' => 'A1']);
        MeasurementUnit::factory()->create(['code' => 'gone'])->delete();
        $row = ['clinic_id' => 50, 'category_id' => $this->category, 'sku' => 'B1', 'name' => 'B', 'base_unit_code' => 'pcs', 'lot_tracking' => false, 'expiry_tracking' => false];
        $query = fn () => DB::table('inventory_items')->where('id', $id);
        foreach ([
            fn () => DB::table('inventory_items')->insert([...$row, 'sku' => 'A1']),
            fn () => DB::table('inventory_items')->insert([...$row, 'sku' => 'b 1']),
            fn () => DB::table('inventory_items')->insert([...$row, 'category_id' => $this->foreignCategory]),
            fn () => DB::table('inventory_items')->insert([...$row, 'base_unit_code' => 'gone']),
            fn () => DB::table('inventory_items')->insert([...$row, 'expiry_tracking' => true]),
            fn () => $query()->update(['sku' => 'Z9']),
            fn () => $query()->update(['clinic_id' => 51]),
            fn () => $query()->delete(),
            fn () => DB::table('measurement_units')->where('code', 'pcs')->update(['precision' => 2]),
            fn () => DB::table('inventory_categories')->where('id', $this->category)->update(['deleted_at' => now()]),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('The database accepted an invalid write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('inventory_items', 2);
            }
        }

        DB::unprepared("CREATE TRIGGER stop_item_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'inventory_item' BEGIN SELECT RAISE(ABORT, 'test'); END");
        $this->post(self::URL, $this->input(['sku' => 'ROLLED']))->assertServerError();
        $this->assertDatabaseMissing('inventory_items', ['sku' => 'ROLLED']);
    }

    public function test_the_seeder_adds_sample_items_once(): void
    {
        $this->seed([MeasurementUnitSeeder::class, InventoryCategorySeeder::class]);
        $this->seed(InventoryItemSeeder::class);
        $this->seed(InventoryItemSeeder::class);
        $this->assertSame(count(InventoryItemSeeder::ITEMS), DB::table('inventory_items')->where('clinic_id', 50)->count());
    }

    public function test_the_category_is_shown_and_sorted_by_its_translated_name(): void
    {
        DB::table('locales')->insertOrIgnore(['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true]);
        DB::table('clinics')->where('id', 50)->update(['default_locale_code' => 'fa-AF']);
        DB::table('inventory_category_translations')->insert(['clinic_id' => 50, 'category_id' => $this->category, 'locale_code' => 'fa-AF', 'display_name' => 'مواد مصرفی']);
        $this->item(50, $this->category);

        $this->get(self::URL.'?sort=category')->assertInertia(fn (Assert $page) => $page
            ->where('items.data.0.category_name', 'مواد مصرفی')
            ->where('categories.0.name', 'مواد مصرفی'));
    }

    public function test_the_unit_is_shown_and_sorted_by_its_translated_name(): void
    {
        app()->setLocale('fa-AF');
        DB::table('locales')->insertOrIgnore(['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true]);
        $this->actor->forceFill(['locale_code' => 'fa-AF'])->save();
        DB::table('measurement_unit_translations')->insert(['unit_code' => 'pcs', 'locale_code' => 'fa-AF', 'display_name' => 'عدد', 'short_label' => 'عدد']);
        $this->item(50, $this->category);

        $this->get(self::URL.'?sort=unit')->assertInertia(fn (Assert $page) => $page
            ->where('items.data.0.unit_name', 'عدد')
            ->where('units', fn ($units): bool => collect($units)->firstWhere('code', 'pcs')['name'] === 'عدد'));
    }
}
