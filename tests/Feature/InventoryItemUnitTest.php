<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\InventoryCategory;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryItemUnit;
use App\Models\Inventory\MeasurementUnit;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Inventory\MeasurementUnits;
use Database\Seeders\Finance\InventoryCategorySeeder;
use Database\Seeders\Inventory\InventoryItemSeeder;
use Database\Seeders\Inventory\InventoryItemUnitSeeder;
use Database\Seeders\Reference\MeasurementUnitSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 124 inventory_item_units: clinic scope, sheet cases, audit, database guards and the gaps closed on 122 and 123. */
class InventoryItemUnitTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/inventory-item-units';

    private User $actor;

    private int $item;

    private int $foreignItem;

    private int $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->grant(Permission::VIEW_INVENTORY_ITEM_UNITS, Permission::CREATE_INVENTORY_ITEM_UNITS, Permission::UPDATE_INVENTORY_ITEM_UNITS,
            Permission::VIEW_INVENTORY_ITEMS, Permission::UPDATE_INVENTORY_ITEMS);
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        MeasurementUnit::factory()->create(['code' => 'pcs', 'name' => 'Piece']);
        MeasurementUnit::factory()->create(['code' => 'box', 'name' => 'Box']);
        MeasurementUnit::factory()->create(['code' => 'carton', 'name' => 'Carton']);
        $this->item = $this->item(50, 'GLOVE', 'Gloves');
        $this->foreignItem = $this->item(51, 'GLOVE', 'Other clinic gloves');
        $this->foreign = $this->row(51, $this->foreignItem, ['barcode' => '0001']);
        $this->actingAs($this->actor);
    }

    private function grant(string ...$codes): void
    {
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach ($codes as $code) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
    }

    private function revoke(string ...$codes): void
    {
        DB::table('role_permissions')->whereIn('permission_id', DB::table('permissions')->whereIn('code', $codes)->pluck('id'))->delete();
    }

    private function item(int $clinic, string $sku, string $name): int
    {
        $category = InventoryCategory::query()->where('clinic_id', $clinic)->value('id')
            ?? InventoryCategory::factory()->create(['clinic_id' => $clinic, 'code' => 'CONSUMABLES'])->id;
        $item = InventoryItem::factory()->make(['sku' => $sku, 'name' => $name, 'base_unit_code' => 'pcs', 'category_id' => $category]);
        $item->forceFill(['clinic_id' => $clinic])->save();

        return $item->id;
    }

    /** @param array<string, mixed> $override */
    private function row(int $clinic, int $item, array $override = []): int
    {
        $row = InventoryItemUnit::factory()->make(['item_id' => $item, 'unit_code' => 'box', ...$override]);
        $row->forceFill(['clinic_id' => $clinic])->save();

        return $row->id;
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function input(array $override = []): array
    {
        return ['item_id' => $this->item, 'unit_code' => 'box', 'base_units_per_unit' => '100', 'barcode' => '', ...$override];
    }

    /** @return array<string, mixed> */
    private function change(string $quantity, ?string $barcode = null): array
    {
        return ['base_units_per_unit' => $quantity, 'barcode' => $barcode];
    }

    private function mine(?string $barcode = null): InventoryItemUnit
    {
        return InventoryItemUnit::withTrashed()->where('clinic_id', 50)->where('barcode', $barcode)->sole();
    }

    public function test_pack_quantity_is_multiplied_by_base_units_per_pack(): void
    {
        $this->post(self::URL, $this->input(['base_units_per_unit' => '10']))->assertSessionHasNoErrors();
        $this->assertSame('20', (string) $this->mine()->baseQuantity('2'));
    }

    public function test_a_valid_create_and_update_succeed_and_are_audited(): void
    {
        $this->post(self::URL, $this->input(['barcode' => ' 0042 ']))->assertSessionHasNoErrors();
        $row = $this->mine('0042');
        $this->assertSame([$this->item, 'box', '100.0000'], [$row->item_id, $row->unit_code, $row->base_units_per_unit]);
        $url = self::URL.'/'.$row->id;
        $this->put($url, $this->change('50.5', '0042'))->assertSessionHasNoErrors();
        $this->put($url, $this->change('50.5000', '0042'))->assertSessionHasNoErrors();
        $this->delete($url)->assertSessionHasNoErrors();
        $this->assertNotNull($this->mine('0042')->deleted_at);
        $this->post($url.'/restore')->assertSessionHasNoErrors();
        $this->assertSame(['50.5000', null], [$this->mine('0042')->base_units_per_unit, $this->mine('0042')->deleted_at]);

        $logs = AuditLog::where('entity_type', 'inventory_item_unit')->get();
        $this->assertEqualsCanonicalizing(array_map(fn (string $event) => "clinic.inventory_item_unit_{$event}",
            ['created', 'updated', 'archived', 'restored']), $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame([$this->actor->id, 50], [(int) $log->actor_id, $log->clinic_id]);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_bad_input_is_rejected_and_the_quantity_limits_hold(): void
    {
        foreach (['item_id' => 999999, 'unit_code' => 'zz', 'base_units_per_unit' => '0', 'barcode' => '12 34'] as $field => $value) {
            $this->post(self::URL, $this->input([$field => $value]))->assertSessionHasErrors($field);
        }
        foreach (['-1', '0.0000', '1.00001', '10000000000', '1e3', ''] as $quantity) {
            $this->post(self::URL, $this->input(['base_units_per_unit' => $quantity]))->assertSessionHasErrors('base_units_per_unit');
        }
        foreach ([str_repeat('9', 161), "1\u{202E}2", "1\t2"] as $barcode) {
            $this->post(self::URL, $this->input(['barcode' => $barcode]))->assertSessionHasErrors('barcode');
        }
        $this->post(self::URL, $this->input(['clinic_id' => 51, 'id' => 9]))->assertSessionHasErrors(['clinic_id', 'id']);
        $this->assertDatabaseCount('inventory_item_units', 1);

        $this->post(self::URL, $this->input(['base_units_per_unit' => '9999999999.9999', 'barcode' => str_repeat('9', 160)]))->assertSessionHasNoErrors();
        $this->assertSame('9999999999.9999', $this->mine(str_repeat('9', 160))->base_units_per_unit);
        $this->post(self::URL, $this->input(['unit_code' => 'carton', 'base_units_per_unit' => '0.0001']))->assertSessionHasNoErrors();
        $this->assertSame('0.0001', InventoryItemUnit::where('unit_code', 'carton')->sole()->base_units_per_unit);
    }

    public function test_one_unit_may_repeat_only_with_different_barcodes_and_one_quantity(): void
    {
        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();
        $this->post(self::URL, $this->input())->assertSessionHasErrors('barcode');
        $this->post(self::URL, $this->input(['barcode' => 'A1', 'base_units_per_unit' => '99']))->assertSessionHasErrors('base_units_per_unit');
        $this->post(self::URL, $this->input(['barcode' => 'A1']))->assertSessionHasNoErrors();
        $this->post(self::URL, $this->input(['barcode' => 'A2']))->assertSessionHasNoErrors();
        // Another clinic's barcode is no obstacle; this clinic's is, even on another unit or once archived.
        $this->post(self::URL, $this->input(['barcode' => '0001', 'unit_code' => 'carton']))->assertSessionHasNoErrors();
        $this->post(self::URL, $this->input(['barcode' => 'A1', 'unit_code' => 'carton']))->assertSessionHasErrors('barcode');
        $this->delete(self::URL.'/'.$this->mine('A2')->id);
        $this->post(self::URL, $this->input(['barcode' => 'A2']))->assertSessionHasErrors('barcode');
        $this->put(self::URL.'/'.$this->mine('A1')->id, $this->change('100', 'A2'))->assertSessionHasErrors('barcode');
        $this->put(self::URL.'/'.$this->mine('A1')->id, $this->change('100'))->assertSessionHasErrors('barcode');

        // A new quantity on one row is written to every row of the item and unit, archived ones too.
        $this->put(self::URL.'/'.$this->mine('A1')->id, $this->change('120', 'A1'))->assertSessionHasNoErrors();
        $this->assertSame(['120.0000'], InventoryItemUnit::withTrashed()->where('clinic_id', 50)->where('unit_code', 'box')
            ->get()->pluck('base_units_per_unit')->unique()->values()->all());
        $this->assertSame(3, AuditLog::where('action', 'clinic.inventory_item_unit_updated')->count());
    }

    public function test_the_base_unit_holds_one_and_item_and_unit_never_change(): void
    {
        $this->post(self::URL, $this->input(['unit_code' => 'pcs', 'base_units_per_unit' => '2']))->assertSessionHasErrors('base_units_per_unit');
        $this->post(self::URL, $this->input(['unit_code' => 'pcs', 'base_units_per_unit' => '1', 'barcode' => 'P1']))->assertSessionHasNoErrors();
        $url = self::URL.'/'.$this->mine('P1')->id;
        $this->put($url, $this->change('2', 'P1'))->assertSessionHasErrors('base_units_per_unit');
        $this->put($url, [...$this->change('1', 'P1'), 'item_id' => $this->item, 'unit_code' => 'box'])->assertSessionHasErrors(['item_id', 'unit_code']);
    }

    public function test_another_clinics_records_cannot_be_linked_read_or_changed(): void
    {
        $this->post(self::URL, $this->input(['item_id' => $this->foreignItem]))->assertSessionHasErrors('item_id');
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->has('rows.data', 0)->has('items', 1));
        $this->get(self::URL.'?item='.$this->foreignItem)->assertInertia(fn (Assert $page) => $page->has('rows.data', 0));
        $url = self::URL.'/'.$this->foreign;
        $this->put($url, $this->change('5'))->assertNotFound();
        $this->delete($url)->assertNotFound();
        $this->post($url.'/restore')->assertNotFound();
        $this->get('/clinic/51/inventory-item-units')->assertForbidden()
            ->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('rows'));
        $this->post('/clinic/51/inventory-item-units', $this->input(['item_id' => $this->foreignItem]))->assertForbidden();
        $this->assertDatabaseHas('inventory_item_units', ['id' => $this->foreign, 'barcode' => '0001', 'deleted_at' => null]);
        $this->assertDatabaseCount('inventory_item_units', 1);
    }

    public function test_permissions_default_deny_and_view_cannot_change(): void
    {
        $id = $this->row(50, $this->item);
        $this->get('/clinic/50/inventory-items')->assertInertia(fn (Assert $page) => $page->where('viewUnits', true));
        $this->revoke(Permission::CREATE_INVENTORY_ITEM_UNITS, Permission::UPDATE_INVENTORY_ITEM_UNITS);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('abilities', ['view' => true, 'create' => false, 'update' => false])->where('clinicContext.inventoryItemUnits', true));
        $this->post(self::URL, $this->input())->assertForbidden();
        $this->put(self::URL.'/'.$id, $this->change('5'))->assertForbidden();
        $this->delete(self::URL.'/'.$id)->assertForbidden();
        $this->post(self::URL.'/'.$id.'/restore')->assertForbidden();
        $this->revoke(Permission::VIEW_INVENTORY_ITEM_UNITS);
        $this->get(self::URL)->assertForbidden();
        $this->get('/clinic/50/inventory-items')->assertInertia(fn (Assert $page) => $page->where('viewUnits', false));
        $this->actingAs(User::factory()->create(['scope' => 'platform']))->get(self::URL)->assertForbidden();
        auth()->logout();
        $this->get(self::URL)->assertRedirect(route('login'));
    }

    public function test_listing_searches_filters_sorts_and_paginates(): void
    {
        foreach (range(1, 26) as $number) {
            $this->row(50, $this->item, ['barcode' => sprintf('B-%02d', $number)]);
        }
        $other = $this->item(50, 'MIRROR', '100% mirror');
        $this->row(50, $other, ['unit_code' => 'carton', 'base_units_per_unit' => '12']);

        $this->get(self::URL.'?page=2')->assertInertia(fn (Assert $page) => $page->where('rows.total', 27)->has('rows.data', 2));
        $this->get(self::URL.'?q=b-07')->assertInertia(fn (Assert $page) => $page->where('rows.total', 1));
        $this->get(self::URL.'?q=%25')->assertInertia(fn (Assert $page) => $page->where('rows.total', 1));
        $this->get(self::URL.'?q=glove')->assertInertia(fn (Assert $page) => $page->where('rows.total', 26));
        $this->get(self::URL."?item={$other}&unit=carton")->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)
            ->where('rows.data.0.unit_name', 'Carton')->where('rows.data.0.base_unit_name', 'Piece')->where('rows.data.0.base_units_per_unit', '12.0000'));
        $this->get(self::URL.'?sort=barcode&dir=desc')->assertInertia(fn (Assert $page) => $page->where('rows.data.0.barcode', 'B-26'));
        $this->get(self::URL.'?sort=id;x&archived=yes')->assertInertia(fn (Assert $page) => $page->where('filters.sort', 'name')->where('rows.total', 0));
    }

    public function test_a_row_needs_a_current_item_and_unit_and_settles_them(): void
    {
        $this->post(self::URL, $this->input(['barcode' => 'A1']))->assertSessionHasNoErrors();
        $url = self::URL.'/'.$this->mine('A1')->id;
        $item = '/clinic/50/inventory-items/'.$this->item;

        // The base unit is settled and the unit cannot be archived, even once the row is archived.
        $this->delete($url)->assertSessionHasNoErrors();
        $current = InventoryItem::findOrFail($this->item);
        $this->put($item, ['name' => 'Gloves', 'category_id' => $current->category_id, 'base_unit_code' => 'carton',
            'lot_tracking' => false, 'expiry_tracking' => false])->assertSessionHasErrors('base_unit_code');
        $units = app(MeasurementUnits::class);
        try {
            $units->setArchived('box', true);
            $this->fail('A unit in use was archived.');
        } catch (ValidationException) {
            $this->assertDatabaseHas('measurement_units', ['code' => 'box', 'deleted_at' => null]);
        }

        $this->delete($item)->assertSessionHasNoErrors();
        $this->post($url.'/restore')->assertSessionHasErrors('unit');
        $this->post(self::URL, $this->input())->assertSessionHasErrors('item_id');
        $this->post($item.'/restore')->assertSessionHasNoErrors();
        $this->post($url.'/restore')->assertSessionHasNoErrors();

        $units->setArchived('carton', true);
        $this->post(self::URL, $this->input(['unit_code' => 'carton']))->assertSessionHasErrors('unit_code');
    }

    public function test_the_database_guards_rows_and_an_audit_failure_rolls_back(): void
    {
        $id = $this->row(50, $this->item, ['barcode' => 'A1']);
        MeasurementUnit::factory()->create(['code' => 'gone'])->delete();
        $row = ['clinic_id' => 50, 'item_id' => $this->item, 'unit_code' => 'carton', 'base_units_per_unit' => 5, 'barcode' => null];
        $query = fn () => DB::table('inventory_item_units')->where('id', $id);
        foreach ([
            fn () => DB::table('inventory_item_units')->insert([...$row, 'barcode' => 'A1']),
            fn () => DB::table('inventory_item_units')->insert([...$row, 'barcode' => 'B 1']),
            fn () => DB::table('inventory_item_units')->insert([...$row, 'barcode' => '']),
            fn () => DB::table('inventory_item_units')->insert([...$row, 'base_units_per_unit' => 0]),
            fn () => DB::table('inventory_item_units')->insert([...$row, 'base_units_per_unit' => 1.00001]),
            fn () => DB::table('inventory_item_units')->insert([...$row, 'item_id' => $this->foreignItem]),
            fn () => DB::table('inventory_item_units')->insert([...$row, 'unit_code' => 'gone']),
            fn () => DB::table('inventory_item_units')->insert([...$row, 'unit_code' => 'pcs']),
            fn () => DB::table('inventory_item_units')->insert([...$row, 'unit_code' => 'box', 'barcode' => 'B1']),
            fn () => $query()->update(['unit_code' => 'carton']),
            fn () => $query()->delete(),
            fn () => DB::table('measurement_units')->where('code', 'box')->update(['deleted_at' => now()]),
            fn () => DB::table('inventory_items')->where('id', $this->item)->update(['base_unit_code' => 'carton']),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('The database accepted an invalid write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('inventory_item_units', 2);
            }
        }
        // A direct quantity change also reaches the other rows of the item and unit.
        $second = $this->row(50, $this->item, ['barcode' => 'A2']);
        $query()->update(['base_units_per_unit' => 7]);
        $this->assertSame('7.0000', InventoryItemUnit::findOrFail($second)->base_units_per_unit);

        DB::unprepared("CREATE TRIGGER stop_unit_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'inventory_item_unit' BEGIN SELECT RAISE(ABORT, 'test'); END");
        $this->put(self::URL.'/'.$id, $this->change('8', 'A1'))->assertServerError();
        $this->assertSame('7.0000', InventoryItemUnit::findOrFail($second)->base_units_per_unit);
    }

    public function test_the_seeder_adds_sample_rows_once(): void
    {
        $this->seed([MeasurementUnitSeeder::class, InventoryCategorySeeder::class]);
        $this->seed(InventoryItemSeeder::class);
        $this->seed(InventoryItemUnitSeeder::class);
        $this->seed(InventoryItemUnitSeeder::class);
        $this->assertSame(count(InventoryItemUnitSeeder::ROWS), DB::table('inventory_item_units')->where('clinic_id', 50)->count());
    }

    public function test_both_units_are_shown_and_sorted_by_their_translated_names(): void
    {
        app()->setLocale('fa-AF');
        DB::table('locales')->insertOrIgnore(['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true]);
        $this->actor->forceFill(['locale_code' => 'fa-AF'])->save();
        DB::table('measurement_unit_translations')->insert(['unit_code' => 'pcs', 'locale_code' => 'fa-AF', 'display_name' => 'عدد', 'short_label' => 'عدد']);
        $this->row(50, $this->item);

        $this->get(self::URL.'?sort=unit')->assertInertia(fn (Assert $page) => $page
            ->where('rows.data.0.base_unit_name', 'عدد')
            ->where('items.0.base_unit_name', 'عدد')
            ->where('units', fn ($units): bool => collect($units)->firstWhere('code', 'pcs')['name'] === 'عدد'));
    }

    public function test_item_translation_is_visible_in_search_results_and_choices_only_with_permission(): void
    {
        $this->grant(Permission::VIEW_INVENTORY_ITEM_TRANSLATIONS);
        $this->row(50, $this->item);
        $id = $this->item;
        $url = self::URL.'?sort=name&q=Local';
        $list = 'rows';
        DB::table('inventory_item_translations')->insert(['clinic_id' => 50, 'item_id' => $id, 'locale_code' => 'en', 'display_name' => 'Local item']);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where($list.'.data.0.item_name', 'Local item')->where('items.0.name', 'Local item'));
        DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', Permission::VIEW_INVENTORY_ITEM_TRANSLATIONS)->value('id'))->delete();
        $this->get($url)->assertInertia(fn (Assert $page) => $page->has($list.'.data', 0)->where('items.0.name', 'Gloves'));
    }
}
