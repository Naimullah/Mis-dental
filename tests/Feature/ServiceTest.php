<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Permissions\Permission;
use App\Models\Services\Service;
use App\Models\Services\ServiceCategory;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ServiceTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/master-data/services';

    private User $owner;

    private ServiceCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->category = ServiceCategory::factory()->create(['name' => 'Endodontics']);
    }

    public function test_create_change_status_filter_and_signed_audit(): void
    {
        $this->actingAs($this->owner)->post(self::URL, $this->input(['code' => ' RCT ', 'name' => 'Ärztlich']))
            ->assertSessionHasNoErrors();
        $id = Service::query()->sole()->id;
        $change = ['category_id' => $this->category->id, 'name' => 'Root canal', 'default_duration_minutes' => 60];

        $this->put(self::URL."/{$id}", $change)->assertSessionHasNoErrors();
        $this->put(self::URL."/{$id}", $change)->assertSessionHasNoErrors();
        $this->patch(self::URL."/{$id}/status", ['is_active' => false])->assertSessionHasNoErrors();
        $this->get(self::URL."?state=inactive&q=rct&category={$this->category->id}")->assertInertia(fn (Assert $page) => $page
            ->component('platform/master-data/services/index')
            ->has('services.data', 1)->where('services.data.0.category_name', 'Endodontics')
            ->where('services.data.0.default_duration_minutes', 60));
        $this->get(self::URL.'?state=active')->assertInertia(fn (Assert $page) => $page->has('services.data', 0));
        $this->patch(self::URL."/{$id}/status", ['is_active' => true])->assertSessionHasNoErrors();
        $this->delete(self::URL."/{$id}")->assertMethodNotAllowed();

        $events = AuditLog::query()->where('entity_type', 'service')->orderBy('id')->get();
        $this->assertSame(
            ['service.created', 'service.updated', 'service.deactivated', 'service.reactivated'],
            $events->pluck('action')->all(),
        );
        foreach ($events as $event) {
            $this->assertTrue(app(AuditTrail::class)->verify($event));
        }
    }

    public function test_code_category_and_duration_rules(): void
    {
        $this->actingAs($this->owner);
        $inactive = ServiceCategory::factory()->create();
        DB::table('service_categories')->where('id', $inactive->id)->update(['is_active' => false]);
        $existing = Service::factory()->create(['code' => 'ÄB', 'category_id' => $this->category->id]);

        $this->post(self::URL, $this->input(['code' => 'äb']))->assertSessionHasErrors('code');
        $this->post(self::URL, $this->input(['category_id' => $inactive->id]))->assertSessionHasErrors('category_id');
        $this->post(self::URL, $this->input(['category_id' => 99999]))->assertSessionHasErrors('category_id');
        foreach ([0, 1441, 1.5, 'soon'] as $minutes) {
            $this->post(self::URL, $this->input(['default_duration_minutes' => $minutes]))
                ->assertSessionHasErrors('default_duration_minutes');
        }
        $this->post(self::URL, $this->input(['is_active' => false]))->assertSessionHasErrors('is_active');
        $this->put(self::URL."/{$existing->id}", $this->input(['code' => 'NEW']))->assertSessionHasErrors('code');
        $this->assertDatabaseCount('services', 1);
        $this->assertSame(0, AuditLog::query()->where('entity_type', 'service')->count());

        // A category deactivated later keeps its services editable, but accepts no new one.
        DB::table('service_categories')->where('id', $this->category->id)->update(['is_active' => false]);
        $this->put(self::URL."/{$existing->id}", [
            'category_id' => $this->category->id, 'name' => 'Still here', 'default_duration_minutes' => null,
        ])->assertSessionHasNoErrors();
        $this->post(self::URL, $this->input())->assertSessionHasErrors('category_id');
    }

    public function test_view_and_manage_are_separate_and_denied_by_default(): void
    {
        $service = Service::factory()->create(['category_id' => $this->category->id]);
        $nobody = User::factory()->create();
        $this->get(self::URL)->assertRedirect('/login');
        $this->actingAs($nobody)->get(self::URL)->assertForbidden();
        $this->post(self::URL, $this->input())->assertForbidden();

        $viewer = User::factory()->create();
        $this->grant($viewer, Permission::VIEW_SERVICES);
        $this->actingAs($viewer)->get(self::URL)
            ->assertInertia(fn (Assert $page) => $page->where('canManage', false)->has('services.data', 1));
        $this->post(self::URL, $this->input())->assertForbidden();
        $this->put(self::URL."/{$service->id}", $this->input())->assertForbidden();
        $this->patch(self::URL."/{$service->id}/status", ['is_active' => false])->assertForbidden();

        $manager = User::factory()->create();
        $this->grant($manager, Permission::MANAGE_SERVICES);
        $this->actingAs($manager)->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('canManage', true));
        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();

        // A clinic account never reaches the platform catalog, even with the permission linked.
        $staff = User::factory()->create(['scope' => 'clinic']);
        $this->actingAs($staff)->get(self::URL)->assertForbidden();
    }

    public function test_database_guards_the_catalog(): void
    {
        $service = Service::factory()->create(['code' => 'KEEP', 'category_id' => $this->category->id]);
        $row = ['category_id' => $this->category->id, 'code' => 'NEW', 'name' => 'Name'];
        $writes = [
            fn () => DB::table('services')->insert([...$row, 'code' => 'keep']),
            fn () => DB::table('services')->insert([...$row, 'category_id' => 99999]),
            fn () => DB::table('services')->insert([...$row, 'name' => ' ']),
            fn () => DB::table('services')->insert([...$row, 'default_duration_minutes' => 0]),
            fn () => DB::table('services')->insert([...$row, 'default_duration_minutes' => 1441]),
            fn () => DB::table('services')->insert([...$row, 'default_duration_minutes' => 1.5]),
            fn () => DB::table('services')->where('id', $service->id)->update(['code' => 'OTHER']),
            fn () => DB::table('services')->where('id', $service->id)->delete(),
            fn () => DB::table('service_categories')->where('id', $this->category->id)->delete(),
        ];

        foreach ($writes as $index => $write) {
            try {
                DB::transaction($write);
                $this->fail("Expected the database to refuse write {$index}.");
            } catch (QueryException) {
                $this->assertDatabaseCount('services', 1);
            }
        }
        $this->assertDatabaseHas('services', ['id' => $service->id, 'code' => 'KEEP']);
    }

    public function test_validation_messages_name_fields_in_the_interface_language(): void
    {
        DB::table('locales')->insert([
            'code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true,
        ]);
        $this->actingAs($this->owner)->withSession(['locale' => 'fa-AF']);

        $this->post(self::URL, $this->input(['name' => str_repeat('x', 181), 'default_duration_minutes' => 0]))
            ->assertSessionHasErrors(['name', 'default_duration_minutes']);
        foreach (['name' => 'Name', 'default_duration_minutes' => 'Default duration (minutes)'] as $field => $label) {
            $message = session('errors')->first($field);
            $this->assertStringContainsString(mb_strtolower(__($label, [], 'fa-AF')), $message);
            $this->assertDoesNotMatchRegularExpression('/\bfield\b|\bmust\b/', $message);
        }
    }

    private function input(array $override = []): array
    {
        return [
            'code' => 'SRV-1', 'category_id' => $this->category->id, 'name' => 'Cleaning',
            'default_duration_minutes' => 30, ...$override,
        ];
    }

    private function grant(User $user, string $code): void
    {
        $role = DB::table('roles')->insertGetId(['code' => 'r'.$user->id, 'name' => 'R'.$user->id, 'scope' => 'platform']);
        app(PermissionCatalog::class)->sync(true);
        DB::table('role_permissions')->insert(['role_id' => $role,
            'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
    }
}
