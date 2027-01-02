<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Medicines\Medicine;
use App\Models\Permissions\Permission as P;
use App\Models\Prescriptions\Prescription;
use App\Models\Prescriptions\PrescriptionItem;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Permissions\PermissionCatalog;
use Database\Seeders\Reference\DemoMedicineSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

final class MedicineTest extends TestCase
{
    use BuildsPrescriptionFixtures;

    private const ALL = [P::VIEW_BRANCH_MEDICINES];
    private const URL = '/platform/master-data/medicines';
    private const DATA = ['code' => ' demo-a_2.1 ', 'generic_name' => ' Synthetic name ', 'is_active' => true];
    private const EDIT = ['generic_name' => 'Revised name', 'is_active' => false];

    private function owner(): User
    {
        $this->withoutVite();
        $user = User::factory()->create(['scope' => 'platform']);
        config(['role-permissions.owner_user_id' => $user->id]);
        $this->actingAs($user);

        return $user;
    }

    public function test_create_update_archive_restore_and_signed_audit(): void
    {
        $owner = $this->owner();
        $this->postJson(self::URL, self::DATA)->assertCreated()->assertJsonPath('id', 1);
        $row = Medicine::sole();
        $this->assertSame(['DEMO-A_2.1', 'Synthetic name', true], [$row->code, $row->generic_name, $row->is_active]);
        $url = self::URL.'/1';
        $this->deleteJson($url)->assertJsonValidationErrors('medicine');
        $this->putJson($url, self::EDIT)->assertOk();
        $this->putJson($url, self::EDIT)->assertOk();
        $this->deleteJson($url)->assertOk();
        $this->assertSoftDeleted($row);
        $this->getJson(self::URL)->assertJsonPath('total', 0);
        $this->getJson(self::URL.'?status=archived')->assertJsonPath('data.0.generic_name', 'Revised name');
        $this->putJson($url, self::EDIT)->assertNotFound();
        $this->postJson(self::URL, self::DATA)->assertJsonValidationErrors('code');
        $this->patchJson($url.'/restore')->assertOk();
        $this->assertFalse(Medicine::sole()->is_active);
        $this->patchJson($url.'/restore')->assertNotFound();
        $logs = AuditLog::where('entity_type', 'medicine')->orderBy('id')->get();
        $this->assertSame(['medicine.created', 'medicine.updated', 'medicine.deleted', 'medicine.restored'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertSame($owner->id, $log->actor_id);
        }
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'generic_name', 'old_value' => 'Synthetic name', 'new_value' => 'Revised name']);
    }

    public function test_schema_and_request_guards(): void
    {
        $this->owner();
        $this->assertSame(['id', 'code', 'generic_name', 'is_active', 'deleted_at'], Schema::getColumnListing('medicines'));
        $this->assertTrue(Schema::hasIndex('medicines', ['deleted_at', 'is_active', 'generic_name', 'id']));
        foreach (['-BAD', 'B AD', 'A/B', str_repeat('A', 41)] as $code) {
            $this->postJson(self::URL, ['code' => $code] + self::DATA)->assertJsonValidationErrors('code');
        }
        foreach ([' ', "x\0y", str_repeat('a', 181)] as $name) {
            $this->postJson(self::URL, ['generic_name' => $name] + self::DATA)->assertJsonValidationErrors('generic_name');
        }
        $this->postJson(self::URL, ['is_active' => 2] + self::DATA)->assertJsonValidationErrors('is_active');
        $this->postJson(self::URL, ['deleted_at' => null] + self::DATA)->assertUnprocessable();
        $this->postJson(self::URL, self::DATA)->assertCreated();
        $this->putJson(self::URL.'/1', ['code' => 'NEW'] + self::EDIT)->assertUnprocessable();
        $table = DB::table('medicines');
        $this->rejected(fn () => $table->delete());
        $this->rejected(fn () => DB::statement('INSERT OR REPLACE INTO medicines SELECT * FROM medicines'));
        foreach (['id' => 10, 'code' => 'CHANGED', 'is_active' => 2, 'deleted_at' => now(), 'generic_name' => ' '] as $field => $value) {
            $this->rejected(fn () => $table->update([$field => $value]));
        }
        foreach (['lower', 'A B', '.A', 'DEMO-A_2.1'] as $code) {
            $this->rejected(fn () => $table->insert(['code' => $code, 'generic_name' => 'Demo', 'is_active' => true]));
        }
    }

    public function test_protection_future_dependency_and_restore_conflict_checks(): void
    {
        $this->owner();
        $row = Medicine::factory()->create(['is_active' => false]);
        $url = self::URL.'/'.$row->id;
        config(['medicines.protected_codes' => [$row->code]]);
        $this->deleteJson($url)->assertJsonValidationErrors('medicine');
        config(['medicines.protected_codes' => []]);
        $ingredient = \App\Models\Ingredients\Ingredient::factory()->create();
        Medicine::whereKey($row->id)->update(['is_active' => true]);
        $pair = ['medicine_id' => $row->id, 'ingredient_id' => $ingredient->id];
        DB::table('medicine_ingredients')->insert($pair);
        Medicine::whereKey($row->id)->update(['is_active' => false]);
        $this->deleteJson($url)->assertJsonValidationErrors('medicine');
        DB::table('medicine_ingredients')->where($pair)->update(['deleted_at' => now()]);
        $this->deleteJson($url)->assertOk();
        config(['medicines.protected_codes' => [$row->code]]);
        $this->patchJson($url.'/restore')->assertJsonValidationErrors('medicine');
        $this->assertSoftDeleted($row);
        $this->rejected(fn () => DB::table('medicines')->update(['deleted_at' => null, 'is_active' => true]));
    }

    public function test_platform_permissions_default_deny_and_read_only_grants(): void
    {
        $this->owner();
        app(PermissionCatalog::class)->sync(true);
        config(['master_data.open_access' => true, 'role-permissions.owner_user_id' => null]);
        $viewer = User::factory()->create(['scope' => 'platform']);
        $this->actingAs($viewer)->get(self::URL)->assertForbidden()->assertInertia(fn (Page $p) => $p->component('errors/forbidden'));
        $role = DB::table('roles')->insertGetId(['code' => 'medicine_reader', 'name' => 'Viewer', 'scope' => 'platform', 'is_system' => false]);
        DB::table('user_roles')->insert(['user_id' => $viewer->id, 'role_id' => $role, 'assigned_at' => now()]);
        DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => P::where('code', P::VIEW_MEDICINES)->value('id')]);
        $this->actingAs($viewer->fresh())->getJson(self::URL)->assertOk();
        $this->postJson(self::URL, self::DATA)->assertForbidden();
        $this->putJson(self::URL.'/1', self::EDIT)->assertForbidden();
        $this->deleteJson(self::URL.'/1')->assertForbidden();
        $this->patchJson(self::URL.'/1/restore')->assertForbidden();
    }

    public function test_branch_lookup_is_active_only_and_cannot_change_shared_data(): void
    {
        [$f, $actor] = $this->setupBranch();
        $url = "/clinics/51/branches/{$f['branch']}/medicines";
        Medicine::factory()->create(['code' => 'ACTIVE']);
        Medicine::factory()->create(['is_active' => false]);
        Medicine::factory()->create(['is_active' => false])->delete();
        $this->getJson($url)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.code', 'ACTIVE')->assertJsonMissingPath('data.0.deleted_at');
        $this->postJson($url.'/lookup', ['q' => 'acti'])->assertJsonPath('total', 1);
        $this->get($url)->assertOk()->assertInertia(fn (Page $page) => $page->component('medicines/index')
            ->where('medicinesUrl', $url)->where('initial.total', 1)->where('abilities', []));
        $this->getJson($url.'?status=archived')->assertUnprocessable();
        $this->postJson(self::URL, self::DATA)->assertForbidden();
        $this->deleteJson(self::URL.'/1')->assertForbidden();
        $this->actingAs($this->staff($f, false, []))->getJson($url)->assertForbidden();
        $this->actingAs($this->staff($this->fixture(52, true)))->postJson($url.'/lookup')->assertForbidden();
    }

    public function test_name_corrections_do_not_modify_patient_records_or_prescription_snapshots(): void
    {
        [$f, , $base, $draft] = $this->setupBranch();
        $this->actingAs($this->staff($f, false, [P::VIEW_PATIENTS, P::VIEW_SENSITIVE_PATIENT_DATA, P::VIEW_PRESCRIPTIONS, P::CREATE_PRESCRIPTIONS]))
            ->postJson($base, $draft)->assertCreated();
        $item = PrescriptionItem::factory()->forPrescription(Prescription::sole())->create(['medicine_name_snapshot' => 'Original']);
        DB::table('patient_allergies')->insert(['clinic_id' => 51, 'patient_id' => $f['patient'], 'created_at' => now(), 'updated_at' => now(),
            'substance_name' => 'Original', 'reaction' => 'Synthetic', 'severity' => 'mild']);
        $this->owner();
        $row = Medicine::factory()->create(['generic_name' => 'Original']);
        $this->putJson(self::URL.'/'.$row->id, self::EDIT)->assertOk();
        $this->assertSame('Original', $item->fresh()->medicine_name_snapshot);
        $this->assertSame('Original', DB::table('patient_allergies')->value('substance_name'));
    }

    public function test_prescription_lookup_requires_branch_catalog_access_and_preserves_free_text(): void
    {
        [$f, , $base, $draft] = $this->setupBranch();
        $grants = [P::VIEW_PATIENTS, P::VIEW_SENSITIVE_PATIENT_DATA, P::VIEW_PRESCRIPTIONS, P::CREATE_PRESCRIPTIONS,
            P::UPDATE_PRESCRIPTIONS, P::VIEW_PRESCRIPTION_ITEMS, P::CREATE_PRESCRIPTION_ITEMS];
        $this->actingAs($this->staff($f, false, $grants))->get($base)
            ->assertInertia(fn (Page $page) => $page->where('medicineLookup', null));
        $this->actingAs($this->staff($f, true, [...$grants, P::VIEW_BRANCH_MEDICINES]))->get($base)
            ->assertInertia(fn (Page $page) => $page->where('medicineLookup', dirname($base).'/medicines/lookup'));
        $id = $this->postJson($base, $draft)->assertCreated()->json('id');
        $item = PrescriptionItem::factory()->forPrescription(Prescription::sole())->make()->only(PrescriptionItem::FIELDS);
        $url = "$base/$id/items";
        $this->postJson($url, $this->version($url) + $item)->assertCreated();
        $this->assertDatabaseCount('medicines', 0);
    }

    public function test_audit_failure_rolls_back_create_and_archive(): void
    {
        $this->owner();
        $row = Medicine::factory()->create(['is_active' => false]);
        DB::statement("CREATE TRIGGER fail_medicine BEFORE INSERT ON audit_logs WHEN NEW.entity_type = 'medicine' BEGIN SELECT RAISE(ABORT,'fixture failure'); END");
        $this->postJson(self::URL, self::DATA)->assertStatus(500);
        $this->deleteJson(self::URL.'/'.$row->id)->assertStatus(500);
        $this->assertDatabaseCount('medicines', 1);
        $this->assertNotSoftDeleted($row);
    }

    public function test_demo_seeding_unicode_search_order_and_pagination(): void
    {
        $this->owner();
        $this->seed(DemoMedicineSeeder::class);
        $this->seed(DemoMedicineSeeder::class);
        $this->assertDatabaseCount('medicines', 2);
        Medicine::factory()->count(10)->create();
        foreach (['A', 'B'] as $code) {
            $this->postJson(self::URL, ['code' => $code, 'generic_name' => 'آزمایشی'] + self::DATA)->assertCreated();
        }
        $this->getJson(self::URL.'?q='.urlencode('آزمایشی'))->assertJsonPath('total', 2);
        $this->getJson(self::URL.'?sort=code')->assertJsonPath('data.0.code', 'A');
        $this->getJson(self::URL.'?page=2')->assertJsonCount(4, 'data');
        $this->getJson(self::URL.'?status=inactive')->assertJsonPath('total', 0);
        $this->get(self::URL)->assertOk()->assertInertia(fn (Page $page) => $page->component('medicines/index')
            ->where('can.viewMedicines', true)->where('abilities.create', true)->where('initial.total', 14));
    }
}
