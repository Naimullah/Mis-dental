<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\ClinicServices\ClinicService;
use App\Models\Permissions\Permission;
use App\Models\Services\Service;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 45 clinic services. */
class ClinicServiceCatalogTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/tenants/clinics/50/services';

    private const OTHER = '/platform/tenants/clinics/51/services';

    private const ALL = '/platform/tenants/clinic-services';

    private User $owner;

    private Service $catalog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->catalog = Service::factory()->create(['name' => 'Root canal', 'default_duration_minutes' => 60]);
    }

    public function test_add_change_status_list_and_signed_audit(): void
    {
        $this->actingAs($this->owner)->post(self::URL, $this->input(['code' => ' RCT ', 'service_id' => $this->catalog->id]))
            ->assertSessionHasNoErrors();
        $id = ClinicService::query()->sole()->id;
        $change = ['service_id' => $this->catalog->id, 'display_name' => 'Molar root canal', 'default_duration_minutes' => null];

        $this->put(self::URL."/{$id}", $change)->assertSessionHasNoErrors();
        $this->put(self::URL."/{$id}", $change)->assertSessionHasNoErrors();
        $this->patch(self::URL."/{$id}/status", ['is_active' => false])->assertSessionHasNoErrors();
        $this->get(self::URL.'?state=inactive&q=molar')->assertInertia(fn (Assert $page) => $page
            ->component('platform/tenants/clinics/services/index')
            ->has('services.data', 1)->where('services.data.0.service_name', 'Root canal')
            ->where('services.data.0.default_duration_minutes', null)
            ->where('services.data.0.catalog_duration_minutes', 60)
            ->has('catalogOptions', 1)->where('canManage', true));
        $this->get(self::ALL.'?q='.urlencode(DB::table('clinics')->where('id', 50)->value('name')))
            ->assertInertia(fn (Assert $page) => $page->where('clinic', null)->has('services.data', 1)->where('canManage', false));
        $this->patch(self::URL."/{$id}/status", ['is_active' => true])->assertSessionHasNoErrors();
        $this->delete(self::URL."/{$id}")->assertMethodNotAllowed();

        $events = AuditLog::query()->where('entity_type', 'clinic_service')->orderBy('id')->get();
        $this->assertSame(
            ['clinic.service_created', 'clinic.service_updated', 'clinic.service_deactivated', 'clinic.service_reactivated'],
            $events->pluck('action')->all(),
        );
        foreach ($events as $event) {
            $this->assertSame(50, (int) $event->clinic_id);
            $this->assertTrue(app(AuditTrail::class)->verify($event));
        }
    }

    public function test_code_catalog_link_and_clinic_rules(): void
    {
        $this->actingAs($this->owner);
        $existing = ClinicService::factory()->create(['clinic_id' => 50, 'code' => 'ÄB', 'service_id' => $this->catalog->id]);
        $retired = Service::factory()->create();
        DB::table('services')->where('id', $retired->id)->update(['is_active' => false]);

        $this->post(self::URL, $this->input(['code' => 'äb']))->assertSessionHasErrors('code');
        $this->post(self::URL, $this->input(['service_id' => $retired->id]))->assertSessionHasErrors('service_id');
        $this->post(self::URL, $this->input(['service_id' => 99999]))->assertSessionHasErrors('service_id');
        foreach ([0, 1441, 1.5] as $minutes) {
            $this->post(self::URL, $this->input(['default_duration_minutes' => $minutes]))
                ->assertSessionHasErrors('default_duration_minutes');
        }
        $this->post(self::URL, $this->input(['clinic_id' => 51]))->assertSessionHasErrors('clinic_id');
        $this->put(self::URL."/{$existing->id}", $this->input(['code' => 'NEW']))->assertSessionHasErrors('code');
        $this->assertSame(0, AuditLog::query()->where('entity_type', 'clinic_service')->count());

        // Another clinic may use the same code, and cannot reach this clinic's row.
        $this->post(self::OTHER, $this->input(['code' => 'äb']))->assertSessionHasNoErrors();
        $this->patch(self::OTHER."/{$existing->id}/status", ['is_active' => false])->assertNotFound();
        $this->put(self::OTHER."/{$existing->id}", ['service_id' => null, 'display_name' => 'x', 'default_duration_minutes' => null])
            ->assertNotFound();
        $this->get(self::OTHER)->assertInertia(fn (Assert $page) => $page->has('services.data', 1));

        // A link to a service retired later stays editable; a closed clinic does not.
        DB::table('services')->where('id', $this->catalog->id)->update(['is_active' => false]);
        $keep = ['service_id' => $this->catalog->id, 'display_name' => 'Still here', 'default_duration_minutes' => null];
        $this->put(self::URL."/{$existing->id}", $keep)->assertSessionHasNoErrors();
        DB::table('clinics')->where('id', 50)->update(['status' => 'closed']);
        $this->post(self::URL, $this->input())->assertSessionHasErrors('display_name');
        $this->patch(self::URL."/{$existing->id}/status", ['is_active' => false])->assertSessionHasErrors('display_name');
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page->where('canManage', false)->has('catalogOptions', 0));
    }

    public function test_view_and_manage_are_separate_and_denied_by_default(): void
    {
        $row = ClinicService::factory()->create(['clinic_id' => 50]);
        $this->get(self::URL)->assertRedirect('/login');
        $this->actingAs(User::factory()->create())->get(self::URL)->assertForbidden();
        $this->get(self::ALL)->assertForbidden();
        $this->post(self::URL, $this->input())->assertForbidden();

        $viewer = User::factory()->create();
        $this->grant($viewer, Permission::VIEW_CLINIC_SERVICES);
        $this->actingAs($viewer)->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('canManage', false)->has('services.data', 1)->has('catalogOptions', 0));
        $this->post(self::URL, $this->input())->assertForbidden();
        $this->put(self::URL."/{$row->id}", $this->input())->assertForbidden();
        $this->patch(self::URL."/{$row->id}/status", ['is_active' => false])->assertForbidden();

        $manager = User::factory()->create();
        $this->grant($manager, Permission::MANAGE_CLINIC_SERVICES);
        $this->actingAs($manager)->get(self::ALL)->assertOk();
        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();

        // Clinic accounts have no self-service here yet.
        $this->actingAs(User::factory()->create(['scope' => 'clinic']))->get(self::URL)->assertForbidden();
    }

    public function test_database_guards_clinic_services(): void
    {
        $row = ClinicService::factory()->create(['clinic_id' => 50, 'code' => 'KEEP', 'service_id' => $this->catalog->id]);
        $new = ['clinic_id' => 50, 'code' => 'NEW', 'display_name' => 'Name'];
        $writes = [
            fn () => DB::table('clinic_services')->insert([...$new, 'code' => 'keep']),
            fn () => DB::table('clinic_services')->insert([...$new, 'clinic_id' => 99999]),
            fn () => DB::table('clinic_services')->insert([...$new, 'service_id' => 99999]),
            fn () => DB::table('clinic_services')->insert([...$new, 'display_name' => ' ']),
            fn () => DB::table('clinic_services')->insert([...$new, 'default_duration_minutes' => 1441]),
            fn () => DB::table('clinic_services')->insert([...$new, 'default_duration_minutes' => 1.5]),
            fn () => DB::table('clinic_services')->where('id', $row->id)->update(['clinic_id' => 51]),
            fn () => DB::table('clinic_services')->where('id', $row->id)->update(['code' => 'OTHER']),
            fn () => DB::table('clinic_services')->where('id', $row->id)->delete(),
            fn () => DB::table('services')->where('id', $this->catalog->id)->delete(),
        ];

        foreach ($writes as $index => $write) {
            try {
                DB::transaction($write);
                $this->fail("Expected the database to refuse write {$index}.");
            } catch (QueryException) {
                $this->assertDatabaseCount('clinic_services', 1);
            }
        }
        $this->assertDatabaseHas('clinic_services', ['id' => $row->id, 'clinic_id' => 50, 'code' => 'KEEP']);
    }

    public function test_validation_messages_name_fields_in_the_interface_language(): void
    {
        DB::table('locales')->insertOrIgnore([
            'code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true,
        ]);
        $this->actingAs($this->owner)->withSession(['locale' => 'fa-AF'])
            ->post(self::URL, $this->input(['display_name' => str_repeat('x', 181), 'service_id' => 'abc']))
            ->assertSessionHasErrors(['display_name', 'service_id']);

        foreach (['display_name' => 'Display name', 'service_id' => 'Catalog service'] as $field => $label) {
            $message = session('errors')->first($field);
            $this->assertStringContainsString(mb_strtolower(__($label, [], 'fa-AF')), $message);
            $this->assertDoesNotMatchRegularExpression('/\bfield\b|\bmust\b/', $message);
        }
    }

    private function input(array $override = []): array
    {
        return [
            'code' => 'CS-1', 'service_id' => null, 'display_name' => 'Cleaning',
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
