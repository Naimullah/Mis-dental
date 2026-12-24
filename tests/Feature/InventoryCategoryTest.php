<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\InventoryCategory;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Finance\InventoryCategorySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class InventoryCategoryTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const URL = '/clinic/50/inventory-categories';

    private User $actor;

    private int $otherClinicCategory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->grant(Permission::VIEW_INVENTORY_CATEGORIES, Permission::CREATE_INVENTORY_CATEGORIES, Permission::UPDATE_INVENTORY_CATEGORIES);
        $this->ensureClinic(51);
        DB::table('clinics')->where('id', 51)->update(['status' => 'active']);
        $other = new InventoryCategory;
        $other->forceFill(['clinic_id' => 51, 'code' => 'OTHER', 'name' => 'Other clinic stock']);
        $other->save();
        $this->otherClinicCategory = $other->id;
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
        foreach ($codes as $code) {
            DB::table('role_permissions')->where('permission_id', DB::table('permissions')->where('code', $code)->value('id'))->delete();
        }
    }

    public function test_create_update_and_archive_restore_are_audited(): void
    {
        $this->post(self::URL, ['code' => 'consumables', 'name' => '  Consumables '])->assertSessionHasNoErrors();
        $category = InventoryCategory::query()->where('clinic_id', 50)->sole();
        $this->assertSame(['CONSUMABLES', 'Consumables', true], [$category->code, $category->name, $category->is_active]);
        $this->put(self::URL.'/'.$category->id, ['code' => 'SUPPLIES', 'name' => 'Dental supplies'])->assertSessionHasNoErrors();
        $this->patch(self::URL.'/'.$category->id.'/status', ['is_active' => false])->assertSessionHasNoErrors();
        $this->delete(self::URL.'/'.$category->id)->assertSessionHasNoErrors();
        $this->post(self::URL, ['code' => 'SUPPLIES', 'name' => 'Reused'])->assertSessionHasErrors('code');
        $this->post(self::URL.'/'.$category->id.'/restore')->assertSessionHasNoErrors();
        $category->refresh();
        $this->assertSame('SUPPLIES', $category->code);
        $this->assertFalse($category->is_active);
        $this->assertFalse($category->trashed());

        $logs = AuditLog::query()->where('entity_type', 'inventory_category')->get();
        $this->assertEqualsCanonicalizing([
            'clinic.inventory_category_created', 'clinic.inventory_category_updated', 'clinic.inventory_category_deactivated',
            'clinic.inventory_category_archived', 'clinic.inventory_category_create_refused', 'clinic.inventory_category_restored',
        ], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame(50, (int) $log->clinic_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_duplicate_code_and_invalid_input_are_rejected(): void
    {
        $this->post(self::URL, ['code' => 'RENT', 'name' => 'Rent'])->assertSessionHasNoErrors();
        $this->post(self::URL, ['code' => 'rent', 'name' => 'Again'])->assertSessionHasErrors('code');
        $this->post(self::URL, ['code' => str_repeat('A', 41), 'name' => 'x'])->assertSessionHasErrors('code');
        $this->post(self::URL, ['code' => 'GOOD', 'name' => str_repeat('x', 181)])->assertSessionHasErrors('name');
        $this->post(self::URL, ['code' => 'GOOD', 'name' => 'x', 'clinic_id' => 51, 'is_active' => false])->assertSessionHasErrors(['clinic_id', 'is_active']);
        $this->post(self::URL, ['code' => 'SUPPLIES', 'name' => 'Supplies'])->assertSessionHasNoErrors();
        $id = (int) InventoryCategory::query()->where('clinic_id', 50)->where('code', 'RENT')->value('id');
        $this->put(self::URL.'/'.$id, ['code' => 'SUPPLIES', 'name' => 'Other'])->assertSessionHasErrors('code');
        $this->assertDatabaseCount('inventory_categories', 3);
    }

    public function test_another_clinic_cannot_read_or_change_rows(): void
    {
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->component('clinic/inventory-categories/index')->where('categories.total', 0));
        $this->put(self::URL.'/'.$this->otherClinicCategory, ['code' => 'OTHER', 'name' => 'Changed'])->assertNotFound();
        $this->delete(self::URL.'/'.$this->otherClinicCategory)->assertNotFound();
        $this->get('/clinic/51/inventory-categories')->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('categories'));
        $this->post('/clinic/51/inventory-categories', ['code' => 'NEW', 'name' => 'x'])->assertForbidden();
        $this->put('/clinic/51/inventory-categories/'.$this->otherClinicCategory, ['code' => 'NEW', 'name' => 'x'])->assertForbidden();
        $this->assertDatabaseHas('inventory_categories', ['id' => $this->otherClinicCategory, 'clinic_id' => 51, 'code' => 'OTHER']);
        $this->assertDatabaseCount('inventory_categories', 1);
    }

    public function test_access_defaults_to_deny_without_inventory_permissions(): void
    {
        $category = InventoryCategory::factory()->create(['clinic_id' => 50, 'code' => 'DENY', 'name' => 'Denied']);
        $this->revoke(Permission::VIEW_INVENTORY_CATEGORIES, Permission::CREATE_INVENTORY_CATEGORIES, Permission::UPDATE_INVENTORY_CATEGORIES);
        $this->get(self::URL)->assertForbidden();
        $this->post(self::URL, ['code' => 'NEW', 'name' => 'New'])->assertForbidden();
        $this->put(self::URL.'/'.$category->id, ['code' => 'CHANGED', 'name' => 'Changed'])->assertForbidden();
        $this->assertDatabaseHas('inventory_categories', ['id' => $category->id, 'code' => 'DENY', 'name' => 'Denied']);
    }

    public function test_listing_search_filters_sort_and_paginates(): void
    {
        foreach (range(1, 26) as $number) {
            InventoryCategory::factory()->create(['clinic_id' => 50, 'code' => sprintf('CAT_%02d', $number), 'name' => sprintf('Category %02d', $number)]);
        }
        DB::table('inventory_categories')->where(['clinic_id' => 50, 'code' => 'CAT_26'])->update(['is_active' => false, 'name' => '100% gloves']);
        $this->get(self::URL.'?sort=code&page=2')->assertInertia(fn (Assert $page) => $page->where('categories.total', 26)->has('categories.data', 1));
        $this->get(self::URL.'?q=cat_07')->assertInertia(fn (Assert $page) => $page->where('categories.total', 1));
        $this->get(self::URL.'?q=%25')->assertInertia(fn (Assert $page) => $page->where('categories.total', 1));
        $this->get(self::URL.'?status=inactive')->assertInertia(fn (Assert $page) => $page->where('categories.data.0.code', 'CAT_26'));
        $this->get(self::URL.'?sort=unsafe')->assertInertia(fn (Assert $page) => $page->where('filters.sort', 'name'));
    }

    public function test_sqlite_schema_guards_identity_hard_delete_and_unique_codes(): void
    {
        $columns = array_column(DB::select('PRAGMA table_info(inventory_categories)'), 'name');
        $this->assertSame(['id', 'clinic_id', 'code', 'name', 'is_active', 'deleted_at'], $columns);
        $row = InventoryCategory::factory()->create(['clinic_id' => 50, 'code' => 'KEEP', 'name' => 'Keep']);
        foreach ([
            fn () => DB::table('inventory_categories')->insert(['clinic_id' => 50, 'code' => 'KEEP', 'name' => 'Duplicate']),
            fn () => DB::table('inventory_categories')->insert(['clinic_id' => 999, 'code' => 'GOOD', 'name' => 'Bad clinic']),
            fn () => DB::table('inventory_categories')->where('id', $row->id)->update(['clinic_id' => 51]),
            fn () => DB::table('inventory_categories')->where('id', $row->id)->delete(),
        ] as $write) {
            try {
                $write();
                $this->fail('The database accepted an invalid inventory category write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('inventory_categories', 2);
            }
        }
    }

    public function test_demo_seeder_is_idempotent_and_audits_each_insert(): void
    {
        $this->seed(InventoryCategorySeeder::class);
        $this->seed(InventoryCategorySeeder::class);
        $this->assertSame(11, DB::table('inventory_categories')->count());
        $this->assertSame(10, AuditLog::query()->where('action', 'clinic.inventory_category_created')->where('source', 'console')->count());
    }
}
