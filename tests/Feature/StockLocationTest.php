<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Inventory\StockLocation;
use App\Models\Permissions\Permission;
use App\Services\Audit\AuditTrail;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class StockLocationTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private int $branch;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $actor = $this->clinicUiAdmin();
        $this->branch = (int) DB::table('clinic_branches')->where('clinic_id', 50)->value('id');
        $this->url = "/clinics/50/branches/{$this->branch}/stock-locations";
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach ([Permission::VIEW_STOCK_LOCATIONS, Permission::CREATE_STOCK_LOCATIONS, Permission::UPDATE_STOCK_LOCATIONS] as $permission) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', $permission)->value('id')]);
        }
        $this->actingAs($actor);
    }

    private function input(array $override = []): array
    {
        return ['code' => 'MAIN', 'name' => 'Main store', 'location_type' => 'stockroom', ...$override];
    }

    public function test_create_update_state_archive_restore_and_audit(): void
    {
        $this->post($this->url, $this->input(['code' => ' main ']))->assertSessionHasNoErrors();
        $location = StockLocation::query()->sole();
        $this->assertSame(['MAIN', 'Main store', 'stockroom', 'active'], [$location->code, $location->name, $location->location_type, $location->status->value]);
        $this->put($this->url.'/'.$location->id, ['name' => 'Main stockroom', 'location_type' => 'stockroom'])->assertSessionHasNoErrors();
        $this->patch($this->url.'/'.$location->id.'/deactivate')->assertSessionHasNoErrors();
        $this->patch($this->url.'/'.$location->id.'/deactivate')->assertSessionHasErrors('status');
        $this->delete($this->url.'/'.$location->id)->assertSessionHasNoErrors();
        $this->post($this->url.'/'.$location->id.'/restore')->assertSessionHasNoErrors();
        $this->assertNull($location->fresh()->deleted_at);
        $logs = AuditLog::query()->where('entity_type', 'stock_location')->get();
        $this->assertEqualsCanonicalizing(['stock_location.created', 'stock_location.updated', 'stock_location.deactivated', 'stock_location.archived', 'stock_location.restored'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_database_rejects_duplicate_and_cross_tenant_branch_links(): void
    {
        $this->post($this->url, $this->input())->assertSessionHasNoErrors();
        $this->post($this->url, $this->input(['code' => 'main']))->assertSessionHasErrors('code');
        $this->ensureClinic(51);
        $other = (int) DB::table('clinic_branches')->insertGetId(['clinic_id' => 51, 'code' => 'OTHER', 'name' => 'Other', 'status' => 'draft']);
        try {
            DB::table('stock_locations')->insert(['clinic_id' => 50, 'branch_id' => $other, 'code' => 'BAD', 'name' => 'Bad', 'location_type' => 'store']);
            $this->fail('The cross tenant branch link should fail.');
        } catch (QueryException) {
            $this->assertDatabaseMissing('stock_locations', ['code' => 'BAD']);
        }
        $this->get("/clinics/50/branches/{$other}/stock-locations")->assertNotFound();
        $this->get("/clinics/51/branches/{$other}/stock-locations")->assertForbidden();
    }

    public function test_listing_is_searchable_and_database_checks_status(): void
    {
        $this->post($this->url, $this->input())->assertSessionHasNoErrors();
        $this->get($this->url.'?q=main')->assertInertia(fn (Assert $page) => $page->component('clinic/stock-locations/index')->where('locations.total', 1)->where('branch.id', $this->branch));
        try {
            DB::table('stock_locations')->where('code', 'MAIN')->update(['status' => 'closing']);
            $this->fail('The status check should reject unsupported values.');
        } catch (QueryException) {
            $this->assertDatabaseHas('stock_locations', ['code' => 'MAIN', 'status' => 'active']);
        }
    }

    public function test_listing_searches_sorts_and_paginates_within_the_branch(): void
    {
        foreach (range(1, 26) as $number) {
            DB::table('stock_locations')->insert([
                'clinic_id' => 50,
                'branch_id' => $this->branch,
                'code' => sprintf('LOC-%02d', $number),
                'name' => sprintf('Storage %02d', $number),
                'location_type' => 'stockroom',
                'status' => 'active',
            ]);
        }
        $this->get($this->url.'?page=2&sort=code&dir=desc')->assertInertia(fn (Assert $page) => $page
            ->where('locations.total', 26)->has('locations.data', 1)->where('locations.data.0.code', 'LOC-01'));
        $this->get($this->url.'?q=loc-07')->assertInertia(fn (Assert $page) => $page->where('locations.total', 1)->where('locations.data.0.code', 'LOC-07'));
    }
}
