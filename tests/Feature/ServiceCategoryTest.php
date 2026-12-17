<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Permissions\Permission;
use App\Models\Services\ServiceCategory;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ServiceCategoryTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/master-data/service-categories';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
    }

    public function test_create_change_status_search_and_audit(): void
    {
        $this->actingAs($this->owner)->post(self::URL, ['code' => ' END ', 'name' => 'Endodontics', 'parent_id' => null])
            ->assertSessionHasNoErrors();
        $parent = ServiceCategory::query()->sole()->id;
        $this->post(self::URL, ['code' => 'RCT', 'name' => 'Ärztlich', 'parent_id' => $parent])->assertSessionHasNoErrors();
        $child = ServiceCategory::query()->where('code', 'RCT')->value('id');

        $this->put(self::URL."/{$child}", ['name' => 'Root canal', 'parent_id' => $parent])->assertSessionHasNoErrors();
        $this->put(self::URL."/{$child}", ['name' => 'Root canal', 'parent_id' => $parent])->assertSessionHasNoErrors();
        $this->patch(self::URL."/{$child}/status", ['is_active' => false])->assertSessionHasNoErrors();
        $this->get(self::URL.'?state=inactive&q=root')->assertInertia(fn (Assert $page) => $page
            ->component('platform/master-data/service-categories/index')
            ->has('categories.data', 1)->where('categories.data.0.parent_name', 'Endodontics'));
        $this->patch(self::URL."/{$child}/status", ['is_active' => true])->assertSessionHasNoErrors();
        $this->delete(self::URL."/{$child}")->assertMethodNotAllowed();

        foreach (['created' => 2, 'updated' => 1, 'deactivated' => 1, 'reactivated' => 1] as $event => $count) {
            $this->assertSame($count, DB::table('audit_logs')->where('action', 'service_category.'.$event)->count(), $event);
        }
    }

    public function test_input_code_and_parent_rules(): void
    {
        $this->actingAs($this->owner);
        $top = ServiceCategory::factory()->create(['code' => 'ÄB', 'name' => 'Top']);
        $mid = ServiceCategory::factory()->create(['parent_id' => $top->id]);
        $leaf = ServiceCategory::factory()->create(['parent_id' => $mid->id]);
        $off = ServiceCategory::factory()->create();
        DB::table('service_categories')->where('id', $off->id)->update(['is_active' => false]);

        $this->post(self::URL, ['code' => 'äb', 'name' => 'Again', 'parent_id' => null])->assertSessionHasErrors('code');
        $this->post(self::URL, ['code' => '  ', 'name' => ' ', 'parent_id' => null])->assertSessionHasErrors(['code', 'name']);
        $this->post(self::URL, ['code' => str_repeat('a', 41), 'name' => str_repeat('a', 161), 'parent_id' => null])
            ->assertSessionHasErrors(['code', 'name']);
        $this->post(self::URL, ['code' => 'X', 'name' => 'X', 'parent_id' => $off->id])->assertSessionHasErrors('parent_id');
        $this->post(self::URL, ['code' => 'X', 'name' => 'X', 'parent_id' => 9999])->assertSessionHasErrors('parent_id');
        $this->put(self::URL."/{$top->id}", ['name' => 'Top', 'parent_id' => $leaf->id])->assertSessionHasErrors('parent_id');
        $this->put(self::URL."/{$top->id}", ['name' => 'Top', 'parent_id' => $top->id])->assertSessionHasErrors('parent_id');
        $this->put(self::URL."/{$top->id}", ['code' => 'NEW', 'name' => 'Top', 'parent_id' => null])->assertSessionHasErrors('code');
        $this->put(self::URL.'/9999', ['name' => 'Top', 'parent_id' => null])->assertNotFound();
        $this->assertDatabaseCount('service_categories', 4);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'like', 'service_category.%')->count());
    }

    public function test_database_guards_code_cycles_and_deletion(): void
    {
        $top = ServiceCategory::factory()->create(['code' => 'TOP']);
        $mid = ServiceCategory::factory()->create(['parent_id' => $top->id]);
        $table = fn () => DB::table('service_categories');

        foreach ([
            fn () => $table()->where('id', $top->id)->update(['code' => 'OTHER']),
            fn () => $table()->where('id', $top->id)->update(['parent_id' => $mid->id]),
            fn () => $table()->where('id', $top->id)->update(['parent_id' => $top->id]),
            fn () => $table()->where('id', $mid->id)->delete(),
            fn () => $table()->insert(['code' => 'top', 'name' => 'Duplicate']),
            fn () => $table()->insert(['code' => 'B', 'name' => '  ']),
        ] as $index => $write) {
            try {
                $write();
                $this->fail("Write {$index} was accepted.");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_view_and_manage_permissions(): void
    {
        app(PermissionCatalog::class)->sync(true);
        $viewer = User::factory()->create();
        $role = DB::table('roles')->insertGetId(['code' => 'cat_viewer', 'name' => 'Viewer', 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $viewer->id, 'role_id' => $role, 'assigned_at' => now()]);
        $this->actingAs($viewer)->get(self::URL)->assertForbidden();
        DB::table('role_permissions')->insert(['role_id' => $role,
            'permission_id' => DB::table('permissions')->where('code', Permission::VIEW_SERVICE_CATEGORIES)->value('id')]);
        request()->attributes->replace([]);

        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->post(self::URL, ['code' => 'A', 'name' => 'A', 'parent_id' => null])->assertForbidden();
        $this->actingAs(User::factory()->create(['scope' => 'clinic']))->get(self::URL)->assertForbidden();
        $this->assertDatabaseCount('service_categories', 0);
    }

    public function test_validation_messages_name_fields_in_the_interface_language(): void
    {
        DB::table('locales')->insert([
            'code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true,
        ]);
        $category = ServiceCategory::factory()->create();
        $this->actingAs($this->owner)->withSession(['locale' => 'fa-AF']);
        $long = str_repeat('x', 200);

        $this->post(self::URL, ['code' => $long, 'name' => $long, 'parent_id' => null])->assertSessionHasErrors(['code', 'name']);
        foreach (['code' => 'Code', 'name' => 'Name'] as $field => $label) {
            $this->assertStringContainsString(mb_strtolower(__($label, [], 'fa-AF')), session('errors')->first($field));
        }
        $this->put(self::URL."/{$category->id}/translations/fa-AF", ['display_name' => $long])->assertSessionHasErrors('display_name');
        $this->assertStringContainsString(mb_strtolower(__('Display name', [], 'fa-AF')), session('errors')->first('display_name'));
    }

    public function test_translation_routes_require_authority_and_audit_each_change(): void
    {
        $category = ServiceCategory::factory()->create();
        DB::table('locales')->insert([
            'code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true,
        ]);
        $url = self::URL."/{$category->id}/translations/fa-AF";

        $this->actingAs(User::factory()->create())->put($url, ['display_name' => 'Denied'])->assertForbidden();
        $this->assertDatabaseCount('service_category_translations', 0);

        $this->actingAs($this->owner)->withSession(['locale' => 'fa-AF']);
        $this->put($url, ['display_name' => ' '])->assertSessionHasErrors('display_name');
        $this->put($url, ['display_name' => 'Synthetic first label'])->assertSessionHasNoErrors();
        $this->put($url, ['display_name' => 'Synthetic edited label'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('service_category_translations', 1);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('categories.data.0.localized_name', 'Synthetic edited label'));
        $this->delete($url)->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('service_category_translations', ['deleted_at' => null]);

        $events = AuditLog::query()->where('entity_type', 'service_category_translation')->get();
        $this->assertEqualsCanonicalizing(
            ['service_category.translation_created', 'service_category.translation_updated', 'service_category.translation_removed'],
            $events->pluck('action')->all(),
        );
        foreach ($events as $event) {
            $trail = app(AuditTrail::class);
            $this->assertTrue($trail->verify($event));
            $detail = DB::table('audit_log_changes')->where('audit_log_id', $event->id)->sole();
            $this->assertTrue($trail->verifyChange((array) $detail));
        }
    }
}
