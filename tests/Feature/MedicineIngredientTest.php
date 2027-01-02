<?php

namespace Tests\Feature;

use App\Models\Medicines\Medicine;
use App\Models\Medicines\MedicineIngredient;
use Database\Seeders\Reference\DemoMedicineIngredientSeeder;
use Database\Seeders\Reference\DemoMedicineSeeder;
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

final class MedicineIngredientTest extends TestCase
{
    use BuildsPrescriptionFixtures;

    private const ALL = [P::VIEW_BRANCH_INGREDIENTS, P::VIEW_BRANCH_MEDICINES, P::VIEW_BRANCH_MEDICINE_INGREDIENTS];
    private const URL = '/platform/master-data/medicine-ingredients';
    private const DATA = ['medicine_id' => 1, 'ingredient_id' => 1];
    private const PAIR = self::URL.'/1/1';

    private function owner(): User
    {
        $this->withoutVite();
        $user = User::factory()->create(['scope' => 'platform']);
        config(['role-permissions.owner_user_id' => $user->id]);
        $this->actingAs($user);

        return $user;
    }

    private function revision(bool $removed = false): array
    {
        return ['version' => $this->getJson(self::URL.($removed ? '?status=removed' : ''))->assertOk()->json('data.0.version')];
    }

    public function test_link_correction_restore_and_stale_submission(): void
    {
        $owner = $this->owner();
        Medicine::factory()->create(['is_active' => true]);
        Ingredient::factory()->count(2)->create();
        $this->postJson(self::URL, self::DATA)->assertCreated();
        $first = $this->revision();
        $this->postJson(self::URL, self::DATA)->assertUnprocessable();
        $this->deleteJson(self::PAIR, $first)->assertOk();
        $this->postJson(self::URL, self::DATA)->assertUnprocessable();
        $this->patchJson(self::PAIR.'/restore', $this->revision(true))->assertOk();
        $this->deleteJson(self::PAIR, $first)->assertUnprocessable();
        $this->putJson(self::PAIR, $this->revision() + ['replacement_id' => 2])->assertOk();
        $this->assertSame(2, MedicineIngredient::current()->sole()->ingredient_id);
        $this->assertSame(1, MedicineIngredient::removed()->sole()->ingredient_id);
        $this->putJson(self::URL.'/1/2', $this->revision() + ['replacement_id' => 1])->assertUnprocessable();
        $this->assertSame(2, MedicineIngredient::current()->sole()->ingredient_id);
        $logs = AuditLog::where('entity_type', 'medicine_ingredient')->orderBy('id')->get();
        $this->assertSame(['1:1','1:1','1:1','1:1','1:2'], $logs->pluck('entity_id')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertSame($owner->id, $log->actor_id);
        }
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'previous_id', 'new_value' => '1']);
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'replacement_id', 'new_value' => '2']);
    }

    public function test_failure_on_second_audit_rolls_back_both_pairs(): void
    {
        $this->owner();
        MedicineIngredient::factory()->create();
        Ingredient::factory()->create();
        DB::statement("CREATE TRIGGER fail_link BEFORE INSERT ON audit_logs WHEN NEW.action = 'medicine_ingredient.created'
            BEGIN SELECT RAISE(ABORT,'fixture failure'); END");
        $this->putJson(self::PAIR, $this->revision() + ['replacement_id' => 2])->assertStatus(500);
        $this->assertDatabaseCount('medicine_ingredients', 1);
        $this->assertDatabaseHas('medicine_ingredients', self::DATA + ['deleted_at' => null]);
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'medicine_ingredient']);
    }

    public function test_sql_guards_and_pair_isolation(): void
    {
        $this->owner();
        MedicineIngredient::factory()->create();
        $this->assertSame(['medicine_id','ingredient_id','deleted_at'], Schema::getColumnListing('medicine_ingredients'));
        $links = DB::table('medicine_ingredients');
        $this->rejected(fn () => $links->insert(self::DATA));
        $this->rejected(fn () => $links->insert(['medicine_id' => 1, 'ingredient_id' => 999]));
        $this->rejected(fn () => DB::statement('INSERT OR REPLACE INTO medicine_ingredients VALUES (1,1,NULL)'));
        $this->rejected(fn () => $links->delete());
        $this->rejected(fn () => $links->update(['deleted_at' => 'invalid']));
        $this->rejected(fn () => DB::table('ingredients')->update(['deleted_at' => now()]));
        $this->rejected(fn () => DB::table('medicines')->update(['is_active' => false, 'deleted_at' => now()]));
        $version = $this->revision();
        MedicineIngredient::factory()->create();
        $this->rejected(fn () => $links->where(self::DATA)->update(['ingredient_id' => 2]));
        DB::table('medicine_ingredients')->insert([['medicine_id' => 1, 'ingredient_id' => 2], ['medicine_id' => 2, 'ingredient_id' => 1]]);
        $this->deleteJson(self::PAIR, $version)->assertOk();
        $this->assertSame(3, MedicineIngredient::current()->count());
        $this->assertDatabaseHas('medicine_ingredients', self::DATA);
    }

    public function test_validation_inactive_removal_and_no_automatic_restore(): void
    {
        $this->owner();
        $this->postJson(self::URL, [])->assertUnprocessable();
        $this->postJson(self::URL, self::DATA)->assertUnprocessable();
        MedicineIngredient::factory()->create();
        $this->postJson(self::URL, self::DATA + ['deleted_at' => now()])->assertUnprocessable();
        Medicine::query()->update(['is_active' => false]);
        $this->deleteJson(self::PAIR, $this->revision())->assertOk();
        $revision = $this->revision(true);
        $this->patchJson(self::PAIR.'/restore', $revision)->assertUnprocessable();
        Ingredient::sole()->delete();
        Medicine::query()->update(['is_active' => true]);
        $this->patchJson(self::PAIR.'/restore', $revision)->assertUnprocessable();
        $this->rejected(fn () => DB::table('medicine_ingredients')->update(['deleted_at' => null]));
        Ingredient::withTrashed()->sole()->restore();
        $this->assertSame(0, MedicineIngredient::current()->count());
    }

    public function test_parent_guards_fail_closed_on_unexpected_schema(): void
    {
        $this->owner();
        Ingredient::factory()->create();
        Medicine::factory()->create(['is_active' => false]);
        DB::statement('ALTER TABLE medicine_ingredients RENAME COLUMN deleted_at TO unexpected');
        $this->deleteJson('/platform/master-data/ingredients/1')->assertUnprocessable();
        Schema::rename('medicine_ingredients', 'unavailable');
        $this->deleteJson('/platform/master-data/medicines/1')->assertUnprocessable();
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
        $grant = fn ($code) => DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => P::where('code', $code)->value('id')]);
        config(['role-permission-matrix' => ['ingredient_reader' => ['*.medicine_ingredients.*']]]);
        $this->assertSame([], app(\App\Services\RolePermissions\RolePermissionMatrixSync::class)->sync(false, false)['add']);
        $grant(P::VIEW_MEDICINE_INGREDIENTS);
        $this->actingAs($viewer->fresh())->getJson(self::URL)->assertForbidden();
        $grant(P::VIEW_MEDICINES);
        $grant(P::VIEW_INGREDIENTS);
        $grant(P::UPDATE_MEDICINE_INGREDIENTS);
        $this->actingAs($viewer->fresh())->getJson(self::URL)->assertOk();
        $this->postJson(self::URL, self::DATA)->assertForbidden();
        $this->putJson(self::PAIR)->assertForbidden();
        $this->deleteJson(self::PAIR)->assertForbidden();
        $this->patchJson(self::PAIR.'/restore')->assertForbidden();
    }

    public function test_three_branch_grants_and_current_active_links_only(): void
    {
        [$f] = $this->setupBranch();
        $url = "/clinics/51/branches/{$f['branch']}/medicine-ingredients";
        MedicineIngredient::factory()->count(3)->create();
        Medicine::whereKey(2)->update(['is_active' => false]);
        DB::table('medicine_ingredients')->where('medicine_id', 3)->update(['deleted_at' => now()]);
        $this->getJson($url)->assertOk()->assertJsonPath('total', 1)->assertJsonMissingPath('data.0.version');
        $this->get($url)->assertOk()->assertInertia(fn (Page $page) => $page->component('medicine-ingredients/index')
            ->where('medicineIngredientsUrl', $url)->where('abilities', [])->where('ingredients', []));
        $this->getJson($url.'?status=removed')->assertUnprocessable();
        $this->postJson(self::URL, self::DATA)->assertForbidden();
        foreach (self::ALL as $missing) {
            $this->actingAs($this->staff($f, false, array_diff(self::ALL, [$missing])))->getJson($url)->assertForbidden();
        }
        $this->actingAs($this->staff($this->fixture(52, true)))->getJson($url)->assertForbidden();
    }

    public function test_demo_seed_search_sort_pagination_and_no_regrant(): void
    {
        $this->owner();
        $this->seed([DemoMedicineSeeder::class, DemoIngredientSeeder::class, DemoMedicineIngredientSeeder::class]);
        $this->deleteJson(self::PAIR, $this->revision())->assertOk();
        $this->seed(DemoMedicineIngredientSeeder::class);
        $this->assertDatabaseCount('medicine_ingredients', 2);
        $this->getJson(self::URL.'?q=demo-med-b')->assertJsonPath('total', 1);
        $this->getJson(self::URL.'?q=ingredient&status=removed')->assertJsonPath('total', 1);
        MedicineIngredient::factory()->count(10)->create();
        $this->getJson(self::URL.'?sort=ingredient&page=2')->assertJsonCount(1, 'data');
        $this->get(self::URL)->assertInertia(fn (Page $p) => $p->component('medicine-ingredients/index')
            ->where('can.viewMedicineIngredients', true)->where('abilities.replace', true));
    }
}
