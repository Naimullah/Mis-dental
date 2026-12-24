<?php

namespace Tests\Feature;

use App\Models\AdministrativeAreas\AdministrativeArea;
use App\Models\Audit\AuditLog;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\AdministrativeAreas\AdministrativeAreaService;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Reference\AdministrativeAreaSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class AdministrativeAreaLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/platform/master-data/administrative-areas';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertTrue(app()->environment('testing'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['master_data.open_access' => true, 'role-permissions.owner_user_id' => null]);
        DB::table('countries')->insert(['iso2' => 'AF', 'iso3' => 'AFG', 'english_name' => 'Afghanistan', 'is_active' => true]);
    }

    private function grant(string ...$actions): User
    {
        $user = User::factory()->create(['scope' => 'platform']);
        $role = DB::table('roles')->insertGetId(['code' => 'area_'.$user->id, 'name' => 'Catalog '.$user->id, 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $user->id, 'role_id' => $role, 'assigned_at' => now()]);
        foreach ($actions as $action) {
            $code = 'platform.administrative_areas.'.$action;
            $permission = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        $this->actingAs($user);

        return $user;
    }

    public function test_view_and_each_action_are_separate_even_with_open_access(): void
    {
        $area = AdministrativeArea::factory()->create(['is_active' => false]);
        $url = self::BASE.'/'.$area->id;
        $this->grant('create');
        $this->get(self::BASE)->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('errors/forbidden'));
        $this->postJson(self::BASE, [])->assertForbidden();
        $this->getJson(self::BASE.'/parents?country=AF')->assertForbidden();
        $this->grant('view');
        $this->get(self::BASE.'?country=AF')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('abilities.update', false)->where('abilities.view', true)->where('exportsAvailable.pdf', false));
        $this->postJson(self::BASE, [])->assertForbidden();
        $this->putJson($url, [])->assertForbidden();
        $this->putJson("$url/translations", [])->assertForbidden();
        $this->patchJson("$url/status", ['is_active' => true])->assertForbidden();
        $this->patchJson("$url/archive")->assertForbidden();
        $this->patchJson("$url/restore")->assertForbidden();
        foreach (['pdf', 'xlsx'] as $type) {
            $this->get(self::BASE."/export/$type?country=AF")->assertForbidden();
        }
        $this->assertDatabaseCount('administrative_areas', 1);
        $this->expectException(HttpException::class);
        app(AdministrativeAreaService::class)->archive($area->id);
    }

    public function test_authorized_creation_and_update_record_signed_changes_once(): void
    {
        $creator = $this->grant('view', 'create');
        $input = ['level_code' => 'province', 'canonical_name' => 'First', 'area_code' => 'wx-1'];
        $this->post(self::BASE, $input + ['country_code' => 'AF'])->assertRedirect()->assertSessionHasNoErrors();
        $area = AdministrativeArea::query()->sole();
        $this->assertSame('WX-1', $area->area_code);
        $url = self::BASE.'/'.$area->id;
        $this->putJson($url, $input)->assertForbidden();
        $editor = $this->grant('view', 'update');
        $input['canonical_name'] = 'Second';
        $this->put($url, $input)->assertSessionHasNoErrors()->assertRedirect();
        $this->put($url, $input)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Second', $area->refresh()->canonical_name);
        $trail = app(AuditTrail::class);
        foreach (['created' => $creator, 'updated' => $editor] as $action => $actor) {
            $log = AuditLog::where('action', 'administrative_area.'.$action)->sole();
            $this->assertSame($actor->id, (int) $log->actor_id);
            $this->assertTrue($trail->verify($log));
            $change = DB::table('audit_log_changes')->where('audit_log_id', $log->id)->where('field', 'canonical_name')->sole();
            $this->assertTrue($trail->verifyChange([
                'audit_log_id' => $change->audit_log_id, 'field' => $change->field,
                'old_value' => $change->old_value, 'new_value' => $change->new_value,
                'integrity_hash' => $change->integrity_hash,
            ]));
            $this->assertSame($action === 'created' ? [null, 'First'] : ['First', 'Second'], [$change->old_value, $change->new_value]);
        }
    }

    public function test_archive_hides_children_reserves_codes_and_restore_requires_an_active_country(): void
    {
        $this->grant('view', 'archive', 'create');
        $parent = AdministrativeArea::factory()->create();
        $area = AdministrativeArea::factory()->create(['parent_id' => $parent->id, 'is_active' => false, 'area_code' => 'X-7']);
        $url = self::BASE.'/'.$area->id;
        $this->patch("$url/archive")->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSoftDeleted($area);
        $this->getJson(self::BASE.'/parents?country=AF')->assertJsonCount(1);
        $this->get(self::BASE.'?country=AF&status=archived')->assertInertia(fn (Assert $page) => $page
            ->has('areas.data', 1)->where('areas.data.0.archived', true)->where('areas.data.0.parent_path', $parent->canonical_name));
        $this->postJson(self::BASE, ['country_code' => 'AF', 'level_code' => 'district', 'canonical_name' => 'Other', 'area_code' => 'x-7'])
            ->assertUnprocessable()->assertJsonValidationErrors('area_code');
        $this->patchJson("$url/restore")->assertForbidden();
        $this->grant('view', 'restore');
        DB::table('countries')->where('iso2', 'AF')->update(['is_active' => false]);
        $this->patchJson("$url/restore")->assertUnprocessable()->assertJsonValidationErrors('area');
        DB::table('countries')->where('iso2', 'AF')->update(['is_active' => true]);
        $this->patch("$url/restore")->assertSessionHasNoErrors()->assertRedirect();
        $this->assertFalse($area->refresh()->trashed());
        $this->assertFalse($area->is_active);
        foreach (['archived', 'restored'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['action' => 'administrative_area.'.$event, 'entity_id' => $area->id]);
        }
    }

    public function test_active_used_and_seeded_areas_are_retained(): void
    {
        $this->grant('view', 'update', 'archive');
        $this->seed(AdministrativeAreaSeeder::class);
        $this->seed(AdministrativeAreaSeeder::class);
        $this->assertDatabaseCount('administrative_areas', 34);
        $this->assertTrue(AdministrativeArea::all()->every(fn ($area) => $area->protectedCode()));
        $seed = AdministrativeArea::where('area_code', 'KAB')->sole();
        $this->putJson(self::BASE.'/'.$seed->id, ['area_code' => 'NEW', 'canonical_name' => 'Kabul', 'level_code' => 'province'])
            ->assertUnprocessable()->assertJsonValidationErrors('area_code');
        $this->patch(self::BASE.'/'.$seed->id.'/status', ['is_active' => false])->assertSessionHasNoErrors();
        $parent = AdministrativeArea::factory()->create(['is_active' => false]);
        $child = AdministrativeArea::factory()->create(['parent_id' => $parent->id, 'is_active' => false]);
        DB::table('public_holidays')->insert(['country_code' => 'AF', 'administrative_area_id' => $child->id,
            'name' => 'Test day', 'holiday_date' => '2026-01-01', 'status' => 'draft']);
        $translated = AdministrativeArea::factory()->create(['is_active' => false]);
        DB::table('administrative_area_translations')->insert(['area_id' => $translated->id, 'locale_code' => 'en', 'display_name' => 'Retained', 'deleted_at' => now()]);
        foreach ([$seed, $parent, $child, $translated, AdministrativeArea::factory()->create()] as $row) {
            $this->patchJson(self::BASE.'/'.$row->id.'/archive')->assertUnprocessable()->assertJsonValidationErrors('area');
        }
    }

    public function test_mixed_case_existing_codes_and_reserved_provinces_are_not_reassigned(): void
    {
        $this->grant('view', 'create', 'update');
        $area = AdministrativeArea::factory()->create(['area_code' => 'old-x']);
        foreach (['Old-X', 'kab'] as $code) {
            $this->postJson(self::BASE, ['country_code' => 'AF', 'canonical_name' => 'Other', 'level_code' => 'province', 'area_code' => $code])
                ->assertUnprocessable()->assertJsonValidationErrors('area_code');
        }
        $this->patch(self::BASE.'/'.$area->id.'/status', ['is_active' => false])->assertSessionHasNoErrors();
        $event = AuditLog::where('action', 'administrative_area.deactivated')->sole();
        $this->assertDatabaseHas('audit_log_changes', ['audit_log_id' => $event->id, 'field' => 'is_active', 'old_value' => '1', 'new_value' => '0']);
    }

    public function test_failed_audit_rolls_back(): void
    {
        $this->grant('view', 'create');
        DB::unprepared("CREATE TRIGGER stop_area_audit BEFORE INSERT ON audit_log_changes BEGIN SELECT RAISE(ABORT, 'audit failed'); END");
        $this->postJson(self::BASE, ['country_code' => 'AF', 'level_code' => 'province', 'canonical_name' => 'First'])->assertServerError();
        $this->assertDatabaseCount('administrative_areas', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'administrative_area.created']);
    }

    public function test_sql_guards_and_migration_replay_preserve_populated_data(): void
    {
        $area = AdministrativeArea::factory()->create(['area_code' => 'X1']);
        $migration = require database_path('migrations/reference-data/2026_12_22_190000_protect_administrative_areas.php');
        $migration->down();
        $migration->up();
        $child = AdministrativeArea::factory()->create(['parent_id' => $area->id]);
        foreach ([
            "UPDATE administrative_areas SET parent_id = $child->id WHERE id = $area->id",
            "UPDATE administrative_areas SET canonical_name = ' '",
            'UPDATE administrative_areas SET is_active = 3',
            "UPDATE administrative_areas SET area_code = 'x1' WHERE id = $child->id",
            "DELETE FROM administrative_areas WHERE id = $child->id",
            "INSERT OR REPLACE INTO administrative_areas SELECT * FROM administrative_areas WHERE id = $area->id",
        ] as $statement) {
            try {
                DB::statement($statement);
                $this->fail('Invalid direct write allowed');
            } catch (QueryException $error) {
                $this->assertSame('23000', (string) $error->getCode());
            }
        }
        $this->assertSame('X1', $area->refresh()->area_code);
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_sort_filter_pagination_and_pdf_export(): void
    {
        $this->grant('view', 'export');
        foreach (range(1, 12) as $n) {
            AdministrativeArea::factory()->create(['canonical_name' => sprintf('Region %02d', $n)]);
        }
        AdministrativeArea::factory()->create(['is_active' => false, 'canonical_name' => 'Region 00']);
        $this->get(self::BASE.'?country=AF&level=province&status=active&q=Region&sort=canonical_name&dir=desc&per_page=10&page=2')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('areas.total', 12)
            ->where('areas.data.0.canonical_name', 'Region 02')->has('areas.data', 2));
        $this->get(self::BASE.'/export/pdf?country=AF')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }
}
