<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Permissions\Permission;
use App\Models\Specialties\Specialty;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Permissions\PermissionCatalog;
use App\Services\Specialties\SpecialtyService;
use Database\Seeders\Reference\SpecialtySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Table 109 specialties: sheet cases, permissions, audit, listing, database guards and seed data. */
class SpecialtyTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/platform/master-data/specialties';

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

    public function test_a_valid_create_and_update_succeed_and_are_audited(): void
    {
        $this->post(self::URL, ['code' => ' orthodontics ', 'name' => '  Orthodontics '])->assertSessionHasNoErrors();
        $specialty = Specialty::query()->sole();
        $this->assertSame(['ORTHODONTICS', 'Orthodontics', true], [$specialty->code, $specialty->name, $specialty->is_active]);
        $url = self::URL.'/'.$specialty->id;
        $this->put($url, ['code' => 'ORTHODONTICS', 'name' => 'Orthodontics and dentofacial'])->assertSessionHasNoErrors();
        $this->put($url, ['name' => 'Orthodontics and dentofacial'])->assertSessionHasNoErrors();
        $this->patch($url.'/status', ['is_active' => false])->assertSessionHasNoErrors();
        $this->patch($url.'/status', ['is_active' => true])->assertSessionHasNoErrors();

        $logs = AuditLog::where('entity_type', 'specialty')->get();
        $this->assertEqualsCanonicalizing(['specialty.created', 'specialty.updated', 'specialty.deactivated', 'specialty.activated'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertSame($this->owner->id, (int) $log->actor_id);
            $this->assertTrue(app(AuditTrail::class)->verify($log));
        }
    }

    public function test_a_duplicate_code_is_rejected_by_the_page_the_service_and_the_database(): void
    {
        $this->post(self::URL, ['code' => 'ENDO', 'name' => 'Endodontics'])->assertSessionHasNoErrors();
        $this->post(self::URL, ['code' => 'endo', 'name' => 'Again'])->assertSessionHasErrors('code');
        try {
            app(SpecialtyService::class)->create(['code' => 'ENDO', 'name' => 'Again']);
            $this->fail('The service accepted a duplicate code.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('code', $error->errors());
        }
        try {
            DB::table('specialties')->insert(['code' => 'ENDO', 'name' => 'Direct']);
            $this->fail('The database accepted a duplicate code.');
        } catch (QueryException) {
            $this->assertDatabaseCount('specialties', 1);
        }
        $this->assertSame(2, AuditLog::where('action', 'specialty.write_refused')->where('result', 'failure')->count());
    }

    public function test_invalid_input_and_a_code_change_are_refused(): void
    {
        foreach (['code' => 'A', 'name' => str_repeat('x', 181)] as $field => $value) {
            $this->post(self::URL, array_replace(['code' => 'GOOD', 'name' => 'Good'], [$field => $value]))->assertSessionHasErrors($field);
        }
        foreach (['1ABC', 'AB CD', 'AB-CD', str_repeat('A', 41)] as $code) {
            $this->post(self::URL, ['code' => $code, 'name' => 'Bad'])->assertSessionHasErrors('code');
        }
        $this->post(self::URL, ['code' => 'GOOD', 'name' => "Bad\u{202E}name"])->assertSessionHasErrors('name');
        $this->post(self::URL, ['code' => 'GOOD', 'name' => 'Good', 'is_active' => false, 'id' => 9])->assertSessionHasErrors(['is_active', 'id']);
        $this->assertDatabaseCount('specialties', 0);

        $this->post(self::URL, ['code' => 'GOOD', 'name' => 'Good']);
        $id = Specialty::query()->sole()->id;
        $this->put(self::URL."/{$id}", ['code' => 'OTHER', 'name' => 'Other'])->assertSessionHasErrors('code');
        $this->patch(self::URL."/{$id}/status", [])->assertSessionHasErrors('is_active');
        $this->put(self::URL.'/999', ['name' => 'Missing'])->assertNotFound();
        $this->assertDatabaseHas('specialties', ['id' => $id, 'code' => 'GOOD', 'name' => 'Good', 'is_active' => true]);
    }

    public function test_default_deny_view_only_and_no_delete_route(): void
    {
        $specialty = Specialty::factory()->create(['code' => 'ONE']);
        app(PermissionCatalog::class)->sync(true);
        config(['master_data.open_access' => true, 'role-permissions.owner_user_id' => null]);
        $user = User::factory()->create();
        $this->actingAs($user)->get(self::URL)->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden'));

        $role = DB::table('roles')->insertGetId(['code' => 'specialty_viewer', 'name' => 'Viewer', 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
        DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('code', Permission::VIEW_SPECIALTIES)->value('id')]);
        $this->actingAs($user->fresh());
        $this->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('abilities', ['view' => true, 'create' => false, 'update' => false])->where('can.viewSpecialties', true));
        $this->post(self::URL, ['code' => 'TWO', 'name' => 'Two'])->assertForbidden();
        $this->put(self::URL."/{$specialty->id}", ['name' => 'Changed'])->assertForbidden();
        $this->patch(self::URL."/{$specialty->id}/status", ['is_active' => false])->assertForbidden();
        $this->actingAs($this->owner)->delete(self::URL."/{$specialty->id}")->assertStatus(405);
        $this->assertDatabaseCount('specialties', 1);

        auth()->logout();
        $this->get(self::URL)->assertRedirect(route('login'));
    }

    public function test_listing_searches_filters_sorts_and_paginates(): void
    {
        foreach (range(1, 11) as $number) {
            Specialty::factory()->create(['code' => sprintf('CODE_%02d', $number), 'name' => sprintf('Name %02d', $number)]);
        }
        Specialty::factory()->create(['code' => 'HIDDEN', 'name' => '100% care', 'is_active' => false]);

        $this->get(self::URL.'?per_page=10&page=2&sort=code')->assertInertia(fn (Assert $page) => $page
            ->component('platform/master-data/specialties/index')->where('specialties.total', 12)->has('specialties.data', 2));
        $this->get(self::URL.'?q=code_07')->assertInertia(fn (Assert $page) => $page->where('specialties.total', 1));
        $this->get(self::URL.'?q=%25')->assertInertia(fn (Assert $page) => $page->where('specialties.total', 1));
        $this->get(self::URL.'?status=inactive')->assertInertia(fn (Assert $page) => $page->where('specialties.data.0.code', 'HIDDEN'));
        $this->get(self::URL.'?status=active&sort=code&dir=desc')->assertInertia(fn (Assert $page) => $page->where('specialties.data.0.code', 'CODE_11'));
        $this->get(self::URL.'?sort=id;drop&per_page=7')->assertInertia(fn (Assert $page) => $page
            ->where('filters.sort', 'name')->where('filters.per_page', 25));
    }

    public function test_an_audit_failure_rolls_the_write_back(): void
    {
        DB::unprepared("CREATE TRIGGER stop_specialty_audit BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'specialty' BEGIN SELECT RAISE(ABORT, 'test'); END");
        $this->post(self::URL, ['code' => 'LOST', 'name' => 'Lost'])->assertServerError();
        $this->assertDatabaseCount('specialties', 0);
    }

    public function test_the_database_keeps_codes_fixed_and_refuses_bad_rows_and_deletes(): void
    {
        $columns = array_column(DB::select('PRAGMA table_info(specialties)'), 'name');
        $this->assertSame(['id', 'code', 'name', 'is_active'], $columns);
        $id = DB::table('specialties')->insertGetId(['code' => 'FIXED', 'name' => 'Fixed']);
        $query = fn () => DB::table('specialties')->where('id', $id);
        foreach ([
            fn () => DB::table('specialties')->insert(['code' => 'lower', 'name' => 'x']),
            fn () => DB::table('specialties')->insert(['code' => 'A', 'name' => 'x']),
            fn () => DB::table('specialties')->insert(['code' => 'BLANK', 'name' => '  ']),
            fn () => $query()->update(['code' => 'MOVED']),
            fn () => $query()->update(['is_active' => 5]),
            fn () => $query()->delete(),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('The database accepted an invalid write.');
            } catch (QueryException) {
                $this->assertDatabaseCount('specialties', 1);
            }
        }
    }

    public function test_the_seeder_adds_the_list_once_with_audit_and_not_in_production(): void
    {
        $this->seed(SpecialtySeeder::class);
        $this->seed(SpecialtySeeder::class);
        $this->assertDatabaseCount('specialties', 12);
        $this->assertSame(12, AuditLog::where('action', 'specialty.created')->count());

        $other = Specialty::factory()->create(['code' => 'KEPT', 'name' => 'Kept']);
        $this->app->detectEnvironment(fn () => 'production');
        app(SpecialtySeeder::class)->setContainer($this->app)->__invoke();
        $this->assertDatabaseCount('specialties', 13);
        $this->assertSame('Kept', $other->fresh()->name);
    }
}
