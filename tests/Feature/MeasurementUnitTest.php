<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Inventory\MeasurementUnit;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Permissions\PermissionCatalog;
use Database\Seeders\Reference\MeasurementUnitSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 122 measurement_units: sheet cases, permissions, audit, listing, database guards and seed data. */
class MeasurementUnitTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/master-data/measurement-units';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['master_data.open_access' => false]);
        $this->owner = User::factory()->create();
        config(['role-permissions.owner_user_id' => $this->owner->id]);
        $this->actingAs($this->owner);
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function input(array $override = []): array
    {
        return ['code' => 'ml', 'name' => 'Millilitre', 'dimension' => 'volume', 'precision' => 3, ...$override];
    }

    public function test_a_valid_create_and_update_succeed_and_are_audited(): void
    {
        $this->post(self::URL, $this->input(['code' => ' ML ', 'name' => '  Millilitre ']))->assertSessionHasNoErrors();
        $unit = MeasurementUnit::query()->sole();
        $this->assertSame(['ml', 'Millilitre', 'volume', 3], [$unit->code, $unit->name, $unit->dimension, $unit->precision]);
        $url = self::URL.'/ml';
        $change = ['name' => 'Millilitre (mL)', 'dimension' => 'volume', 'precision' => 2];
        $this->put($url, $change)->assertSessionHasNoErrors();
        $this->put($url, $change)->assertSessionHasNoErrors();
        $this->patch($url.'/status', ['archived' => true])->assertSessionHasNoErrors();
        $this->assertSoftDeleted('measurement_units', ['code' => 'ml']);
        $this->patch($url.'/status', ['archived' => false])->assertSessionHasNoErrors();
        $this->assertNull(MeasurementUnit::query()->sole()->deleted_at);

        $logs = AuditLog::where('entity_type', 'measurement_unit')->get();
        $this->assertEqualsCanonicalizing(['measurement_unit.created', 'measurement_unit.updated', 'measurement_unit.archived',
            'measurement_unit.restored'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame($this->owner->id, (int) $log->actor_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_bad_input_duplicates_and_code_changes_are_refused(): void
    {
        foreach (['code' => '1ml', 'name' => "bad\u{202E}", 'dimension' => 'time', 'precision' => 7] as $field => $value) {
            $this->post(self::URL, $this->input([$field => $value]))->assertSessionHasErrors($field);
        }
        $this->post(self::URL, $this->input(['precision' => -1]))->assertSessionHasErrors('precision');
        $this->post(self::URL, $this->input(['name' => str_repeat('x', 181)]))->assertSessionHasErrors('name');
        $this->assertDatabaseCount('measurement_units', 0);

        $this->post(self::URL, $this->input())->assertSessionHasNoErrors();
        $this->post(self::URL, $this->input())->assertSessionHasErrors('code');
        $this->patch(self::URL.'/ml/status', ['archived' => true]);
        $this->post(self::URL, $this->input())->assertSessionHasErrors('code');
        $this->put(self::URL.'/ml', $this->input())->assertSessionHasErrors('code');
        $this->put(self::URL.'/ml', ['name' => 'x', 'dimension' => 'volume', 'precision' => 1])->assertNotFound();
        $this->put(self::URL.'/absent', ['name' => 'x', 'dimension' => 'volume', 'precision' => 1])->assertNotFound();
        $this->assertSame(2, AuditLog::where('action', 'measurement_unit.write_refused')->count());
    }

    public function test_permissions_default_deny_and_view_cannot_change(): void
    {
        MeasurementUnit::factory()->create(['code' => 'pcs']);
        $reader = User::factory()->create();
        $this->actingAs($reader)->get(self::URL)->assertForbidden()
            ->assertInertia(fn (Assert $page) => $page->component('errors/forbidden')->missing('units'));
        $this->post(self::URL, $this->input())->assertForbidden();

        app(PermissionCatalog::class)->sync(true);
        $role = DB::table('roles')->insertGetId(['code' => 'unit_reader', 'name' => 'Unit reader', 'scope' => 'platform', 'is_system' => false]);
        DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', 'platform.measurement_units.view')->value('id')]);
        DB::table('user_roles')->insert(['user_id' => $reader->id, 'role_id' => $role, 'assigned_at' => now()]);
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('abilities', ['view' => true, 'create' => false, 'update' => false])->has('units.data', 1));
        $this->post(self::URL, $this->input())->assertForbidden();
        $this->put(self::URL.'/pcs', ['name' => 'x', 'dimension' => 'count', 'precision' => 0])->assertForbidden();
        $this->patch(self::URL.'/pcs/status', ['archived' => true])->assertForbidden();

        $this->actingAs(User::factory()->create(['scope' => 'clinic']))->get(self::URL)->assertForbidden();
        auth()->logout();
        $this->get(self::URL)->assertRedirect(route('login'));
    }

    public function test_listing_searches_filters_sorts_and_paginates(): void
    {
        $this->seed(MeasurementUnitSeeder::class);
        MeasurementUnit::query()->findOrFail('pair')->delete();

        $this->get(self::URL.'?per_page=10&page=2')->assertInertia(fn (Assert $page) => $page
            ->component('platform/master-data/measurement-units/index')->where('units.total', 13)->has('units.data', 3));
        $this->get(self::URL.'?q=gram')->assertInertia(fn (Assert $page) => $page->where('units.total', 3));
        $this->get(self::URL.'?q=%25')->assertInertia(fn (Assert $page) => $page->where('units.total', 0));
        $this->get(self::URL.'?dimension=length')->assertInertia(fn (Assert $page) => $page->where('units.total', 3));
        $this->get(self::URL.'?status=archived')->assertInertia(fn (Assert $page) => $page->where('units.total', 1)->where('units.data.0.archived', true));
        $this->get(self::URL.'?status=active')->assertInertia(fn (Assert $page) => $page->where('units.total', 12));
        $this->get(self::URL.'?sort=code&dir=desc')->assertInertia(fn (Assert $page) => $page->where('units.data.0.code', 'set'));
        $this->get(self::URL.'?sort=deleted_at;x')->assertInertia(fn (Assert $page) => $page->where('filters.sort', 'name'));
    }

    public function test_the_database_guards_units_and_an_audit_failure_rolls_back(): void
    {
        $row = ['code' => 'kg', 'name' => 'Kilogram', 'dimension' => 'mass', 'precision' => 3];
        DB::table('measurement_units')->insert($row);
        $query = fn () => DB::table('measurement_units')->where('code', 'kg');
        foreach ([
            fn () => DB::table('measurement_units')->insert($row),
            fn () => DB::table('measurement_units')->insert([...$row, 'code' => 'KG']),
            fn () => DB::table('measurement_units')->insert([...$row, 'code' => 'k g']),
            fn () => $query()->update(['code' => 'kilo']),
            fn () => $query()->update(['name' => ' ']),
            fn () => $query()->update(['dimension' => 'time']),
            fn () => $query()->update(['precision' => 7]),
            fn () => $query()->update(['precision' => 1.5]),
            fn () => $query()->delete(),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('The database accepted an invalid unit.');
            } catch (QueryException) {
                $this->assertDatabaseCount('measurement_units', 1);
            }
        }

        DB::unprepared("CREATE TRIGGER stop_unit_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'measurement_unit' BEGIN SELECT RAISE(ABORT, 'test'); END");
        $this->post(self::URL, $this->input())->assertServerError();
        $this->assertDatabaseCount('measurement_units', 1);
    }

    public function test_the_seeder_adds_each_unit_once_and_leaves_existing_ones(): void
    {
        MeasurementUnit::factory()->create(['code' => 'g', 'name' => 'Kept'])->delete();
        $this->seed(MeasurementUnitSeeder::class);
        $this->seed(MeasurementUnitSeeder::class);
        $this->assertDatabaseCount('measurement_units', count(MeasurementUnitSeeder::UNITS));
        $this->assertDatabaseHas('measurement_units', ['code' => 'g', 'name' => 'Kept']);
        $this->assertSame(count(MeasurementUnitSeeder::UNITS) - 1, AuditLog::where('action', 'measurement_unit.created')->count());
    }
}
