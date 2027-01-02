<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Ingredients\Ingredient;
use App\Models\Permissions\Permission as P;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Permissions\PermissionCatalog;
use Database\Seeders\Reference\DemoIngredientSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

final class IngredientTest extends TestCase
{
    use BuildsPrescriptionFixtures;

    private const ALL = [P::VIEW_BRANCH_INGREDIENTS];
    private const URL = '/platform/master-data/ingredients';
    private const DATA = ['name' => ' Synthetic ingredient '];
    private const EDIT = ['name' => 'Revised name'];

    private function owner(): User
    {
        $this->withoutVite();
        $user = User::factory()->create(['scope' => 'platform']);
        config(['role-permissions.owner_user_id' => $user->id]);
        $this->actingAs($user);

        return $user;
    }

    public function test_create_rename_archive_and_restore_are_audited(): void
    {
        $owner = $this->owner();
        $this->postJson(self::URL, self::DATA)->assertCreated()->assertJsonPath('id', 1);
        $row = Ingredient::sole();
        $this->assertSame('Synthetic ingredient', $row->name);
        $url = self::URL.'/1';
        $this->putJson($url, self::EDIT)->assertOk();
        $this->putJson($url, self::EDIT)->assertOk();
        $this->deleteJson($url)->assertOk();
        $this->assertSoftDeleted($row);
        $this->getJson(self::URL)->assertJsonPath('total', 0);
        $this->getJson(self::URL.'?status=archived')->assertJsonPath('data.0.name', 'Revised name');
        $this->putJson($url, self::EDIT)->assertNotFound();
        $this->deleteJson($url)->assertNotFound();
        $this->postJson(self::URL, ['name' => ' REVISED name '])->assertJsonValidationErrors('name');
        $this->patchJson($url.'/restore')->assertOk();
        $this->assertSame('Revised name', Ingredient::sole()->name);
        $this->patchJson($url.'/restore')->assertNotFound();
        $logs = AuditLog::where('entity_type', 'ingredient')->orderBy('id')->get();
        $this->assertSame(['ingredient.created', 'ingredient.updated', 'ingredient.archived', 'ingredient.restored'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertSame($owner->id, $log->actor_id);
            $this->assertDatabaseHas('audit_log_changes', ['audit_log_id' => $log->id]);
        }
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'name', 'old_value' => 'Synthetic ingredient', 'new_value' => 'Revised name']);
    }

    public function test_schema_origin_and_sql_retention_guards(): void
    {
        $this->owner();
        $this->assertSame(['id', 'name', 'deleted_at'], Schema::getColumnListing('ingredients'));
        $this->assertTrue(Schema::hasIndex('ingredients', ['deleted_at', 'name', 'id']));
        $this->assertTrue(Schema::hasIndex('ingredients', ['name'], 'unique'));
        $table = DB::table('ingredients');
        $table->insert(['name' => 'Fixture']);
        $this->rejected(fn () => $table->delete());
        $this->rejected(fn () => DB::statement('INSERT OR REPLACE INTO ingredients SELECT * FROM ingredients'));
        foreach (['id' => 10, 'deleted_at' => 'invalid', 'name' => ' '] as $field => $value) {
            $this->rejected(fn () => $table->update([$field => $value]));
        }
        foreach (['fixture', '', ' untrimmed', str_repeat('x', 181), "foo\0bar"] as $name) {
            $this->rejected(fn () => $table->insert(['name' => $name]));
        }
        $this->deleteJson(self::URL.'/1')->assertOk();
        $this->rejected(fn () => $table->update(['name' => 'Changed']));
        $this->rejected(fn () => $table->update(['deleted_at' => null, 'name' => 'FIXTURE']));
        $this->expectException(\RuntimeException::class);
        (require database_path('migrations/reference-data/2026_12_31_235100_create_ingredients_table.php'))->down();
    }

    public function test_validation_duplicate_names_case_and_unicode(): void
    {
        $this->owner();
        foreach ([' ', "test\0text", "bad\u{202E}name", str_repeat('ژ', 181)] as $name) {
            $this->postJson(self::URL, ['name' => $name])->assertJsonValidationErrors('name');
        }
        foreach (['id', 'deleted_at', 'is_active', 'clinic_id', 'code'] as $key) {
            $this->postJson(self::URL, [$key => 1] + self::DATA)->assertUnprocessable();
        }
        $this->postJson(self::URL, ['name' => str_repeat('ژ', 180)])->assertCreated();
        $this->postJson(self::URL, self::DATA)->assertCreated();
        $this->postJson(self::URL, ['name' => 'synthetic INGREDIENT'])->assertJsonValidationErrors('name');
        $this->putJson(self::URL.'/1', ['name' => 'SYNTHETIC INGREDIENT'])->assertJsonValidationErrors('name');
        $this->putJson(self::URL.'/2', ['name' => 'Synthetic Ingredient'])->assertOk();
        $this->assertSame('Synthetic Ingredient', Ingredient::findOrFail(2)->name);
        $this->assertDatabaseCount('ingredients', 2);
    }

    public function test_protection_and_future_dependency_checks_fail_closed(): void
    {
        $this->owner();
        $row = Ingredient::factory()->create();
        $url = self::URL.'/'.$row->id;
        config(['ingredients.protected_ids' => [$row->id]]);
        $this->deleteJson($url)->assertJsonValidationErrors('ingredient');
        config(['ingredients.protected_ids' => []]);
        $medicine = \App\Models\Medicines\Medicine::factory()->create(['is_active' => true]);
        $pair = ['medicine_id' => $medicine->id, 'ingredient_id' => $row->id];
        DB::table('medicine_ingredients')->insert($pair);
        $this->deleteJson($url)->assertJsonValidationErrors('ingredient');
        DB::table('medicine_ingredients')->where($pair)->update(['deleted_at' => now()]);
        $this->deleteJson($url)->assertOk();
        config(['ingredients.protected_ids' => [$row->id]]);
        $this->patchJson($url.'/restore')->assertJsonValidationErrors('ingredient');
        $this->assertSoftDeleted($row);
    }

    public function test_platform_permissions_default_deny_and_read_only_grants(): void
    {
        $this->owner();
        app(PermissionCatalog::class)->sync(true);
        config(['master_data.open_access' => true, 'role-permissions.owner_user_id' => null]);
        $viewer = User::factory()->create(['scope' => 'platform']);
        $this->actingAs($viewer)->get(self::URL)->assertForbidden()->assertInertia(fn (Page $p) => $p->component('errors/forbidden'));
        $role = DB::table('roles')->insertGetId(['code' => 'ingredient_reader', 'name' => 'Viewer', 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $viewer->id, 'role_id' => $role, 'assigned_at' => now()]);
        DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => P::where('code', P::VIEW_INGREDIENTS)->value('id')]);
        $this->actingAs($viewer->fresh())->getJson(self::URL)->assertOk();
        $this->postJson(self::URL, self::DATA)->assertForbidden();
        $this->putJson(self::URL.'/1', self::EDIT)->assertForbidden();
        $this->deleteJson(self::URL.'/1')->assertForbidden();
        $this->patchJson(self::URL.'/1/restore')->assertForbidden();
    }

    public function test_clinic_view_is_read_only_scoped_and_excludes_archived_rows(): void
    {
        [$f] = $this->setupBranch();
        $url = "/clinics/51/branches/{$f['branch']}/ingredients";
        Ingredient::factory()->create(['name' => 'Available']);
        Ingredient::factory()->create(['name' => 'Hidden'])->delete();
        $this->getJson($url)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.name', 'Available')
            ->assertJsonMissingPath('data.0.deleted_at')->assertDontSee('Hidden');
        $this->get($url)->assertOk()->assertInertia(fn (Page $page) => $page->component('ingredients/index')
            ->where('ingredientsUrl', $url)->where('initial.total', 1)->where('abilities', []));
        $this->getJson($url.'?status=archived')->assertUnprocessable();
        $this->postJson(self::URL, self::DATA)->assertForbidden();
        $this->deleteJson(self::URL.'/1')->assertForbidden();
        $this->actingAs($this->staff($f, false, []))->getJson($url)->assertForbidden();
        $this->actingAs($this->staff($this->fixture(52, true)))->getJson($url)->assertForbidden();
    }

    public function test_audit_failure_rolls_back_every_action(): void
    {
        $this->owner();
        $row = Ingredient::factory()->create();
        $archived = Ingredient::factory()->create();
        $archived->delete();
        DB::statement("CREATE TRIGGER fail_ingredient BEFORE INSERT ON audit_log_changes BEGIN SELECT RAISE(ABORT,'fixture failure'); END");
        $this->postJson(self::URL, self::DATA)->assertStatus(500);
        $this->putJson(self::URL.'/'.$row->id, self::EDIT)->assertStatus(500);
        $this->deleteJson(self::URL.'/'.$row->id)->assertStatus(500);
        $this->patchJson(self::URL.'/'.$archived->id.'/restore')->assertStatus(500);
        $this->assertDatabaseCount('ingredients', 2);
        $this->assertSame($row->name, Ingredient::sole()->name);
        $this->assertSoftDeleted($archived);
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'ingredient']);
    }

    public function test_synthetic_seed_search_sort_and_pagination(): void
    {
        $this->owner();
        $this->seed(DemoIngredientSeeder::class);
        $this->seed(DemoIngredientSeeder::class);
        $this->assertDatabaseCount('ingredients', 2);
        Ingredient::factory()->count(10)->create();
        $this->postJson(self::URL, ['name' => 'آزمایشی'])->assertCreated();
        $this->getJson(self::URL.'?q='.urlencode('آزمایشی'))->assertJsonPath('total', 1);
        $this->getJson(self::URL.'?q=synthetic')->assertJsonPath('total', 12);
        $this->getJson(self::URL.'?q=%25')->assertJsonPath('total', 0);
        $this->getJson(self::URL.'?sort=descending')->assertJsonPath('data.0.name', 'آزمایشی');
        $this->getJson(self::URL.'?page=2')->assertJsonCount(3, 'data');
        $this->get(self::URL)->assertOk()->assertInertia(fn (Page $page) => $page->component('ingredients/index')
            ->where('can.viewIngredients', true)->where('abilities.create', true)->where('initial.total', 13));
    }
}
