<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\ClinicServices\ClinicService;
use App\Models\ClinicServices\ClinicServicePrice;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Permissions\PermissionCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ClinicServicePriceTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private ClinicService $service;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getConfig('database'));
        $this->withoutVite();
        $this->ensureClinic(50);
        $this->ensureClinic(51);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        foreach (['AFN' => 2, 'JPY' => 0, 'OLD' => 2] as $code => $decimals) {
            DB::table('currencies')->updateOrInsert(['code' => $code],
                ['english_name' => $code, 'minor_units' => $decimals, 'is_active' => $code !== 'OLD']);
        }
        $this->service = ClinicService::factory()->create(['clinic_id' => 50]);
        $this->url = "/platform/tenants/clinics/50/services/{$this->service->id}/prices";
    }

    public function test_upcoming_price_lifecycle_and_signed_audit(): void
    {
        $this->actingAs($this->owner)->post($this->url, $this->input())->assertSessionHasNoErrors();
        $id = ClinicServicePrice::query()->sole()->id;

        $this->put($this->url."/{$id}", $this->input(['unit_price' => '1750.5']))->assertSessionHasNoErrors();
        $this->put($this->url."/{$id}", $this->input(['unit_price' => '1750.50']))->assertSessionHasNoErrors();
        $this->patch($this->url."/{$id}/status", ['is_active' => false])->assertSessionHasNoErrors();
        $this->get($this->url.'?phase=inactive')->assertInertia(fn (Assert $page) => $page
            ->component('platform/tenants/clinics/services/prices')
            ->has('prices.data', 1)->where('prices.data.0.unit_price', '1750.50')->where('prices.data.0.phase', 'inactive'));
        $this->patch($this->url."/{$id}/end", ['effective_to' => $this->day(90)])->assertSessionHasErrors('effective_to');
        $this->patch($this->url."/{$id}/status", ['is_active' => true])->assertSessionHasNoErrors();
        $this->patch($this->url."/{$id}/end", ['effective_to' => $this->day(90)])->assertSessionHasNoErrors();
        $this->patch($this->url."/{$id}/end", ['effective_to' => $this->day(91)])->assertSessionHasErrors('effective_to');
        $this->delete($this->url."/{$id}")->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('clinic_service_prices', ['deleted_at' => null]);

        $events = AuditLog::query()->where('entity_type', 'clinic_service_price')->orderBy('id')->get();
        $this->assertSame(
            array_map(fn (string $event): string => 'clinic.service_price_'.$event,
                ['created', 'updated', 'deactivated', 'reactivated', 'ended', 'removed']),
            $events->pluck('action')->all(),
        );
        foreach ($events as $event) {
            $this->assertSame(50, (int) $event->clinic_id);
            $this->assertTrue(app(AuditTrail::class)->verify($event));
        }
    }

    public function test_amount_date_currency_and_overlap_rules(): void
    {
        $this->actingAs($this->owner);
        foreach (['-1', '1.234', '100000000000', 'ten', ''] as $price) {
            $this->post($this->url, $this->input(['unit_price' => $price]))->assertSessionHasErrors('unit_price');
        }
        $this->post($this->url, $this->input(['currency_code' => 'JPY', 'unit_price' => '10.5']))->assertSessionHasErrors('unit_price');
        $this->post($this->url, $this->input(['currency_code' => 'OLD']))->assertSessionHasErrors('currency_code');
        $this->post($this->url, $this->input(['effective_from' => $this->day(-1)]))->assertSessionHasErrors('effective_from');
        $this->post($this->url, $this->input(['effective_to' => $this->day(30)]))->assertSessionHasErrors('effective_to');
        $this->post($this->url, $this->input(['clinic_id' => 51]))->assertSessionHasErrors('clinic_id');
        $this->assertDatabaseCount('clinic_service_prices', 0);

        $this->post($this->url, $this->input(['effective_to' => $this->day(60)]))->assertSessionHasNoErrors();
        $this->post($this->url, $this->input(['effective_from' => $this->day(59)]))->assertSessionHasErrors('effective_from');
        // The end date is excluded, and another currency has its own periods.
        $this->post($this->url, $this->input(['effective_from' => $this->day(60)]))->assertSessionHasNoErrors();
        $this->post($this->url, $this->input(['currency_code' => 'JPY', 'unit_price' => '10']))->assertSessionHasNoErrors();

        // A deactivated price frees its period, and cannot come back over its replacement.
        $first = ClinicServicePrice::query()->where('effective_to', $this->day(60))->sole();
        $this->patch($this->url."/{$first->id}/status", ['is_active' => false])->assertSessionHasNoErrors();
        $this->post($this->url, $this->input(['effective_to' => $this->day(60)]))->assertSessionHasNoErrors();
        $this->patch($this->url."/{$first->id}/status", ['is_active' => true])->assertSessionHasErrors('effective_from');
    }

    public function test_a_started_price_only_ends_and_parents_limit_changes(): void
    {
        $this->actingAs($this->owner);
        $started = ClinicServicePrice::factory()->create($this->parent() + ['effective_from' => $this->day(-10)]);
        $item = $this->url."/{$started->id}";

        $this->put($item, $this->input())->assertSessionHasErrors('unit_price');
        $this->delete($item)->assertSessionHasErrors('unit_price');
        $this->patch($item.'/status', ['is_active' => false])->assertSessionHasErrors('unit_price');
        $this->patch($item.'/end', ['effective_to' => $this->day(-1)])->assertSessionHasErrors('effective_to');
        $this->patch($item.'/end', ['effective_to' => $this->day(5)])->assertSessionHasNoErrors();

        DB::table('clinic_services')->where('id', $this->service->id)->update(['is_active' => false]);
        $this->post($this->url, $this->input())->assertSessionHasErrors('unit_price');
        DB::table('clinics')->where('id', 50)->update(['status' => 'closed']);
        $this->post($this->url, $this->input())->assertSessionHasErrors('unit_price');
        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->where('canManage', false)->has('prices.data', 1));

        // Another clinic cannot reach this service's prices.
        $other = str_replace('/50/', '/51/', $this->url);
        $this->get($other)->assertNotFound();
        $this->post($other, $this->input())->assertNotFound();
        $this->delete($other."/{$started->id}")->assertNotFound();
    }

    public function test_view_and_manage_are_separate_and_denied_by_default(): void
    {
        $price = ClinicServicePrice::factory()->create($this->parent());

        $services = User::factory()->create();
        $this->grant($services, Permission::VIEW_CLINIC_SERVICES);
        $this->actingAs($services)->get($this->url)->assertForbidden();
        $this->get('/platform/tenants/clinics/50/services')
            ->assertInertia(fn (Assert $page) => $page->where('canViewPrices', false));

        $viewer = User::factory()->create();
        $this->grant($viewer, Permission::VIEW_CLINIC_SERVICES);
        $this->grant($viewer, Permission::VIEW_CLINIC_SERVICE_PRICES);
        $this->actingAs($viewer)->get($this->url)->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->post($this->url, $this->input())->assertForbidden();
        $this->put($this->url."/{$price->id}", $this->input())->assertForbidden();
        $this->patch($this->url."/{$price->id}/status", ['is_active' => false])->assertForbidden();
        $this->patch($this->url."/{$price->id}/end", ['effective_to' => $this->day(90)])->assertForbidden();
        $this->delete($this->url."/{$price->id}")->assertForbidden();

        // The price permission alone does not open the clinic's services.
        $only = User::factory()->create();
        $this->grant($only, Permission::MANAGE_CLINIC_SERVICE_PRICES);
        $this->actingAs($only)->get($this->url)->assertForbidden();
    }

    public function test_database_guards_prices(): void
    {
        $upcoming = ClinicServicePrice::factory()->create($this->parent());
        $started = ClinicServicePrice::factory()->create([...$this->parent(), 'currency_code' => 'JPY', 'effective_from' => $this->day(-5)]);
        $foreign = ClinicService::factory()->create(['clinic_id' => 51]);
        $row = [...$this->parent(), 'currency_code' => 'AFN', 'unit_price' => 5, 'effective_from' => $this->day(1), 'effective_to' => $this->day(2)];
        $where = fn (ClinicServicePrice $price) => DB::table('clinic_service_prices')->where('id', $price->id);
        $writes = [
            fn () => DB::table('clinic_service_prices')->insert([...$row, 'effective_from' => $this->day(40), 'effective_to' => null]),
            fn () => DB::table('clinic_service_prices')->insert([...$row, 'clinic_service_id' => $foreign->id]),
            fn () => DB::table('clinic_service_prices')->insert([...$row, 'unit_price' => -1]),
            fn () => DB::table('clinic_service_prices')->insert([...$row, 'unit_price' => 'ten']),
            fn () => DB::table('clinic_service_prices')->insert([...$row, 'effective_from' => '2027-02-30']),
            fn () => DB::table('clinic_service_prices')->insert([...$row, 'effective_to' => $this->day(1)]),
            fn () => $where($upcoming)->update(['clinic_id' => 51, 'clinic_service_id' => $foreign->id]),
            fn () => $where($started)->update(['unit_price' => 1]),
            fn () => $where($started)->update(['is_active' => false]),
            fn () => $where($started)->delete(),
            fn () => DB::table('clinic_services')->where('id', $this->service->id)->delete(),
        ];

        foreach ($writes as $index => $write) {
            try {
                DB::transaction($write);
                $this->fail("Expected the database to refuse write {$index}.");
            } catch (QueryException) {
                $this->assertDatabaseCount('clinic_service_prices', 2);
            }
        }
        $where($started)->update(['effective_to' => $this->day(10)]);
        $this->assertSame($this->day(10), $where($started)->value('effective_to'));
    }

    public function test_validation_messages_name_fields_in_the_interface_language(): void
    {
        DB::table('locales')->insertOrIgnore(['code' => 'fa-AF', 'english_name' => 'Dari', 'text_direction' => 'RTL', 'is_active' => true]);
        $this->actingAs($this->owner)->withSession(['locale' => 'fa-AF'])
            ->post($this->url, ['currency_code' => '', 'unit_price' => 'x', 'effective_from' => 'soon'])
            ->assertSessionHasErrors(['currency_code', 'unit_price', 'effective_from']);

        foreach (['currency_code' => 'Currency', 'unit_price' => 'Unit price', 'effective_from' => 'Effective from'] as $field => $label) {
            $message = session('errors')->first($field);
            $this->assertStringContainsString(mb_strtolower(__($label, [], 'fa-AF')), $message);
            $this->assertDoesNotMatchRegularExpression('/\bfield\b|\bmust\b/', $message);
        }
    }

    private function day(int $offset): string
    {
        return now()->utc()->addDays($offset)->toDateString();
    }

    private function parent(): array
    {
        return ['clinic_id' => 50, 'clinic_service_id' => $this->service->id, 'currency_code' => 'AFN'];
    }

    private function input(array $override = []): array
    {
        return ['currency_code' => 'AFN', 'unit_price' => '1500', 'effective_from' => $this->day(30), 'effective_to' => null, ...$override];
    }

    private function grant(User $user, string $code): void
    {
        $role = DB::table('roles')->insertGetId(['code' => 'r'.$user->id.'p'.crc32($code), 'name' => $user->id.' '.$code, 'scope' => 'platform']);
        app(PermissionCatalog::class)->sync(true);
        DB::table('role_permissions')->insert(['role_id' => $role,
            'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
    }
}
