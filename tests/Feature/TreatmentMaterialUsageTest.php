<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\InventoryCategory;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryLot;
use App\Models\Inventory\MeasurementUnit;
use App\Models\Inventory\StockLocation;
use App\Models\Inventory\StockTransaction;
use App\Models\Inventory\TreatmentMaterialUsage;
use App\Models\Permissions\Permission;
use App\Models\TreatmentPlans\SessionProcedure;
use App\Models\TreatmentPlans\TreatmentSession;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Inventory\TreatmentMaterialUsageSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class TreatmentMaterialUsageTest extends TestCase
{
    use BuildsExaminationFixtures, RefreshDatabase;

    private User $actor;

    /** @var array<string,int> */
    private array $f;

    private TreatmentSession $session;

    private InventoryItem $item;

    private StockLocation $location;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        foreach (['AFN' => 2, 'JPY' => 0, 'KWD' => 3] as $code => $places) {
            DB::table('currencies')->insertOrIgnore(['code' => $code, 'english_name' => $code, 'minor_units' => $places, 'is_active' => true]);
        }
        $this->f = $f = $this->fixture(50, true);
        $this->activate($f);
        $this->actor = User::factory()->create(['scope' => 'clinic']);
        $this->actingAs($this->actor);
        $member = DB::table('user_branch_memberships')->insertGetId(['clinic_id' => 50, 'branch_id' => $f['branch'],
            'user_id' => $this->actor->id, 'starts_at' => now()->subDay()->utc()->toDateTimeString(), 'status' => 'active']);
        $role = DB::table('roles')->insertGetId(['code' => 'material_staff', 'scope' => 'clinic', 'clinic_id' => 50, 'name' => 'Staff', 'is_system' => false]);
        foreach ([Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_SESSIONS, Permission::VIEW_SESSION_PROCEDURES, Permission::VIEW_INVENTORY_LOTS,
            Permission::VIEW_TREATMENT_MATERIAL_USAGES, Permission::CREATE_TREATMENT_MATERIAL_USAGES, Permission::UPDATE_TREATMENT_MATERIAL_USAGES,
            Permission::POST_TREATMENT_MATERIAL_USAGES, Permission::REVERSE_TREATMENT_MATERIAL_USAGES] as $code) {
            $permission = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        DB::table('user_branch_roles')->insert(['membership_id' => $member, 'role_id' => $role, 'assigned_by' => $f['user']]);
        MeasurementUnit::factory()->create(['code' => 'pcs', 'precision' => 0]);
        $this->item = $this->makeItem(50, 'MIRROR');
        $this->location = StockLocation::factory()->forBranch(50, $f['branch'])->create(['name' => 'Chair store']);
        $this->session = $this->makeSession($f);
        $this->url = "/clinics/50/branches/{$f['branch']}/treatment-sessions/{$this->session->id}/materials";
    }

    private function activate(array $f): void
    {
        DB::table('clinics')->where('id', $f['clinic'])->update(['status' => 'active']);
        $entity = DB::table('clinic_legal_entities')->insertGetId(['clinic_id' => $f['clinic'], 'country_code' => 'AF',
            'legal_name' => 'Test Ltd', 'registration_number' => 'DEMO-'.$f['clinic'], 'registration_status' => 'registered',
            'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('clinic_branches')->where('id', $f['branch'])->update(['status' => 'active', 'legal_entity_id' => $entity,
            'currency_code' => 'AFN', 'country_iso2' => 'AF', 'default_locale_code' => 'en', 'time_zone' => 'Asia/Kabul']);
    }

    private function makeSession(array $f, array $path = ['in_progress']): TreatmentSession
    {
        return TreatmentSession::factory()->moved($path, $f['user'])->create(['clinic_id' => $f['clinic'], 'branch_id' => $f['branch'],
            'patient_id' => $f['patient'], 'dentist_id' => $f['dentist'], 'created_by' => $f['user']]);
    }

    private function makeItem(int $clinic, string $sku, bool $tracking = false): InventoryItem
    {
        return InventoryItem::factory()->create(['clinic_id' => $clinic, 'category_id' => InventoryCategory::factory()->create(['clinic_id' => $clinic])->id,
            'sku' => $sku, 'base_unit_code' => 'pcs', 'lot_tracking' => $tracking, 'expiry_tracking' => $tracking]);
    }

    private function data(array $overrides = []): array
    {
        return $overrides + ['procedure_id' => null, 'item_id' => $this->item->id, 'stock_location_id' => $this->location->id,
            'lot_id' => null, 'quantity_base' => '3', 'unit_cost_snapshot' => '1.2350', 'expected_currency' => 'AFN'];
    }

    private function createDraft(array $overrides = []): TreatmentMaterialUsage
    {
        $this->post($this->url, $this->data($overrides))->assertRedirect()->assertSessionHasNoErrors();

        return TreatmentMaterialUsage::latest('id')->firstOrFail();
    }

    private function procedure(TreatmentSession $session, array $path = ['performed']): SessionProcedure
    {
        return SessionProcedure::factory()->moved($path, $this->f['user'])->create(['clinic_id' => 50, 'session_id' => $session->id,
            'clinic_service_id' => $this->f['service'], 'created_by' => $this->f['user']]);
    }

    private function revoke(string $code): void
    {
        DB::table('role_permissions')->where('permission_id', Permission::where('code', $code)->value('id'))->delete();
    }

    public function test_usage_deducts_once_and_reverses_exactly_once(): void
    {
        $role = DB::table('roles')->where('code', 'material_staff')->value('id');
        foreach ([Permission::VIEW_STOCK_TRANSACTIONS, Permission::VIEW_STOCK_TRANSACTION_LINES, Permission::CREATE_STOCK_TRANSACTION_LINES,
            Permission::POST_STOCK_TRANSACTIONS, Permission::REVERSE_STOCK_TRANSACTIONS] as $code) {
            $permission = Permission::where('code', $code)->first() ?? Permission::factory()->create(['code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission->id]);
        }
        $path = $this->url.'/'.$this->createDraft()->id;
        $this->patch($path.'/post')->assertSessionHasErrors('status');
        $this->assertDatabaseCount('stock_transactions', 0);
        $stock = StockTransaction::factory()->forBranch(50, $this->f['branch'])->create();
        $url = "/clinics/50/branches/{$this->f['branch']}/stock-transactions/{$stock->id}";
        $this->post($url.'/lines', ['item_id' => $this->item->id, 'stock_location_id' => $this->location->id,
            'quantity_delta_base' => '5', 'unit_cost_snapshot' => '1.2350', 'expected_currency' => 'AFN'])->assertRedirect()->assertSessionHasNoErrors();
        $this->patch($url.'/post')->assertRedirect()->assertSessionHasNoErrors();
        foreach ([1, 2] as $retry) {
            $this->patch($path.'/post')->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertEquals(2, DB::table('stock_transaction_lines')->sum('quantity_delta_base'));
        $this->assertDatabaseHas('stock_balances', ['clinic_id' => 50, 'item_id' => $this->item->id, 'quantity_base' => 2]);
        $this->assertDatabaseHas('treatment_material_usages', ['status' => 'posted']);
        $this->patch($url.'/reverse', ['reason' => 'Return'])->assertSessionHasErrors('status');
        foreach ([1, 2] as $retry) {
            $this->patch($path.'/reverse', ['reason' => 'Documented correction'])->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertEquals(5, DB::table('stock_transaction_lines')->sum('quantity_delta_base'));
        $this->assertDatabaseHas('stock_balances', ['clinic_id' => 50, 'item_id' => $this->item->id, 'quantity_base' => 5]);
        $this->assertDatabaseCount('stock_transactions', 3);
        $this->assertDatabaseHas('treatment_material_usages', ['status' => 'reversed']);
    }

    public function test_create_update_and_signed_changes_with_session_access(): void
    {
        $this->getJson(dirname($this->url))->assertOk()->assertJsonPath('can_view_materials', true);
        $row = $this->createDraft();
        $this->get($this->url)->assertOk()->assertInertia(fn (Assert $p) => $p->component('clinic/treatment-material-usages/index')
            ->where('usages.data.0.total', '3.71')->where('usages.data.0.currency', 'AFN')->where('usages.data.0.editable', true)
            ->where('usages.data.0.base_unit_code', 'pcs')->missing('clinical_notes')->missing('patient_id'));
        $this->put($this->url.'/'.$row->id, $this->data(['quantity_base' => '4']))->assertSessionHasNoErrors();
        $this->put($this->url.'/'.$row->id, $this->data(['quantity_base' => '4']))->assertSessionHasNoErrors();
        $this->assertSame('4.0000', $row->refresh()->quantity_base);
        $logs = AuditLog::where('entity_type', 'treatment_material_usage')->orderBy('id')->get();
        $this->assertSame(['treatment_material_usage.created', 'treatment_material_usage.updated'], $logs->pluck('action')->all());
        foreach ($logs as $log) {
            $this->assertTrue(app(AuditTrail::class)->verify($log));
            $this->assertSame($this->actor->id, $log->actor_id);
            foreach (DB::table('audit_log_changes')->where('audit_log_id', $log->id)->get() as $change) {
                $this->assertTrue(app(AuditTrail::class)->verifyChange((array) $change));
            }
        }
        foreach (['base_unit_code' => 'pcs', 'currency_code' => 'AFN', 'minor_units' => '2'] as $name => $value) {
            $this->assertDatabaseHas('audit_log_changes', ['audit_log_id' => $logs->first()->id, 'field' => $name, 'new_value' => $value]);
        }
    }

    public function test_currency_rounding_and_original_cost_survive_branch_currency_change(): void
    {
        $first = $this->createDraft();
        foreach (['JPY' => '4', 'KWD' => '3.705'] as $code => $total) {
            DB::table('clinic_branches')->where('id', $this->f['branch'])->update(['currency_code' => $code]);
            $this->post($this->url, $this->data())->assertSessionHasErrors('unit_cost_snapshot');
            $this->createDraft(['expected_currency' => $code]);
            $this->get($this->url)->assertInertia(fn (Assert $p) => $p->where('usages.data.0.total', $total)->where('usages.data.0.currency', $code));
        }
        $this->get($this->url)->assertInertia(fn (Assert $p) => $p->where('usages.data.2.currency', 'AFN')
            ->where('usages.data.2.total', '3.71')->where('usages.data.2.editable', false));
        $this->assertDatabaseCount('treatment_material_usages', 3);
        $this->put($this->url.'/'.$first->id, $this->data(['expected_currency' => 'KWD']))->assertSessionHasErrors('unit_cost_snapshot');
    }

    public function test_closed_sessions_and_ineligible_procedures_are_read_only(): void
    {
        $bad = $this->procedure($this->session, []);
        $this->post($this->url, $this->data(['procedure_id' => $bad->id]))->assertSessionHasErrors('procedure_id');
        $other = $this->makeSession($this->f);
        $this->post($this->url, $this->data(['procedure_id' => $this->procedure($other)->id]))->assertSessionHasErrors('procedure_id');
        $procedure = $this->procedure($this->session, ['performed', 'signed']);
        $row = $this->createDraft(['procedure_id' => $procedure->id]);
        DB::table('session_procedures')->where('id', $procedure->id)->update(['status' => 'entered_in_error']);
        $this->put($this->url.'/'.$row->id, $this->data())->assertSessionHasErrors('procedure_id');
        $this->get($this->url)->assertInertia(fn (Assert $p) => $p->where('usages.data.0.editable', false));
        foreach ([[], ['in_progress', 'completed', 'signed'], ['cancelled']] as $states) {
            $session = $this->makeSession($this->f, $states);
            $url = dirname(dirname($this->url)).'/'.$session->id.'/materials';
            $this->post($url, $this->data())->assertSessionHasErrors('status');
        }
        $this->revoke(Permission::VIEW_SESSION_PROCEDURES);
        $this->get($this->url)->assertInertia(fn (Assert $p) => $p->where('usages.total', 0)->has('procedures', 0));
        $this->post($this->url, $this->data(['procedure_id' => $procedure->id]))->assertForbidden();
    }

    public function test_unauthorized_branch_clinic_and_parent_ids_are_rejected(): void
    {
        $other = $this->fixture(51, true);
        $this->activate($other);
        $session = $this->makeSession($other);
        $item = $this->makeItem(51, 'OTHER');
        $location = StockLocation::factory()->forBranch(51, $other['branch'])->create();
        $foreign = TreatmentMaterialUsage::factory()->forSession($session)->create(['item_id' => $item->id, 'stock_location_id' => $location->id]);
        $url = "/clinics/51/branches/{$other['branch']}/treatment-sessions/{$session->id}/materials";
        $this->get($url)->assertForbidden();
        $this->put($url.'/'.$foreign->id, $this->data())->assertForbidden();
        $this->put($this->url.'/'.$foreign->id, $this->data())->assertNotFound();
        $this->get(dirname(dirname($this->url)).'/'.$session->id.'/materials')->assertNotFound();
        foreach (['item_id' => $item->id, 'stock_location_id' => $location->id, 'clinic_id' => 51, 'session_id' => $session->id] as $key => $value) {
            $this->post($this->url, $this->data([$key => $value]))->assertSessionHasErrors($key);
        }
        $this->get($this->url)->assertInertia(fn (Assert $p) => $p->where('usages.total', 0)->has('items', 1)->has('locations', 1));
        $this->actingAs(User::factory()->create(['scope' => 'clinic']));
        $this->get($this->url)->assertForbidden()->assertInertia(fn (Assert $p) => $p->component('errors/forbidden')->missing('usages'));
    }

    public function test_session_branch_and_patient_visibility_apply_even_within_one_clinic(): void
    {
        $branch = DB::table('clinic_branches')->insertGetId(['clinic_id' => 50, 'code' => 'SECOND', 'name' => 'Second',
            'status' => 'active', 'legal_entity_id' => DB::table('clinic_legal_entities')->where('clinic_id', 50)->value('id'),
            'currency_code' => 'AFN', 'country_iso2' => 'AF', 'default_locale_code' => 'en', 'time_zone' => 'Asia/Kabul']);
        $location = StockLocation::factory()->forBranch(50, $branch)->create(['code' => 'SECOND']);
        $this->post($this->url, $this->data(['stock_location_id' => $location->id]))->assertSessionHasErrors('stock_location_id');
        $this->rejectSql(fn () => TreatmentMaterialUsage::factory()->forSession($this->session)
            ->create(['item_id' => $this->item->id, 'stock_location_id' => $location->id]));
        $this->get("/clinics/50/branches/{$branch}/treatment-sessions/{$this->session->id}/materials")->assertForbidden();
        $patient = DB::table('patients')->insertGetId(['clinic_id' => 50, 'patient_no' => 'PT-000055', 'registered_at_branch_id' => $branch,
            'first_name' => 'Other', 'last_name' => 'Patient', 'birth_date_precision' => 'unknown', 'status' => 'active',
            'created_by' => $this->f['user'], 'created_at' => now(), 'updated_at' => now()]);
        $hidden = $this->makeSession(['patient' => $patient] + $this->f);
        $path = dirname(dirname($this->url)).'/'.$hidden->id.'/materials';
        $this->get($path)->assertNotFound();
        $this->post($path, $this->data())->assertNotFound();
        $this->assertDatabaseCount('treatment_material_usages', 0);
    }

    public function test_completed_session_allows_fractional_units_and_stays_visible_after_signing(): void
    {
        MeasurementUnit::factory()->create(['code' => 'kg', 'dimension' => 'mass', 'precision' => 3]);
        $this->item->update(['base_unit_code' => 'kg']);
        $session = $this->makeSession($this->f, ['in_progress', 'completed']);
        $url = dirname(dirname($this->url)).'/'.$session->id.'/materials';
        $this->post($url, $this->data(['quantity_base' => '0.1251']))->assertSessionHasErrors('quantity_base');
        $this->post($url, $this->data(['quantity_base' => '0.1250', 'unit_cost_snapshot' => '12.3456']))->assertSessionHasNoErrors();
        $row = TreatmentMaterialUsage::sole();
        DB::table('treatment_sessions')->where('id', $session->id)->update(['status' => 'signed',
            'signed_at' => '2026-12-19 07:00:00', 'signed_by' => $this->actor->id, 'updated_at' => '2026-12-19 07:00:00']);
        $this->get($url)->assertInertia(fn (Assert $p) => $p->where('usages.data.0.total', '1.54')
            ->where('usages.data.0.editable', false)->where('usages.data.0.quantity_base', '0.1250'));
        $this->put($url.'/'.$row->id, $this->data())->assertSessionHasErrors('status');
        $this->rejectSql(fn () => $row->update(['quantity_base' => '1']));
    }

    public function test_lot_must_match_item_location_dates_and_access(): void
    {
        $item = $this->makeItem(50, 'TRACKED', true);
        $today = now('Asia/Kabul');
        $lot = InventoryLot::factory()->forItem($item)->create(['received_on' => $today->copy()->subWeek()->toDateString(),
            'expiry_date' => $today->toDateString()]);
        $values = ['item_id' => $item->id, 'lot_id' => $lot->id];
        $this->post($this->url, $this->data(['item_id' => $item->id]))->assertSessionHasErrors('lot_id');
        $this->post($this->url, $this->data(['lot_id' => $lot->id]))->assertSessionHasErrors('lot_id');
        $this->post($this->url, $this->data($values))->assertSessionHasErrors('location_ids');
        DB::table('inventory_lot_locations')->insert(['clinic_id' => 50, 'lot_id' => $lot->id, 'stock_location_id' => $this->location->id]);
        $this->createDraft($values);
        $this->get($this->url)->assertInertia(fn (Assert $p) => $p->has('lots', 1)->where('usages.data.0.lot_code', $lot->lot_code));
        $lot->update(['expiry_date' => $today->copy()->subDay()->toDateString()]);
        $this->post($this->url, $this->data($values))->assertSessionHasErrors('expiry_date');
        $lot->update(['received_on' => $today->copy()->addDay()->toDateString(), 'expiry_date' => $today->copy()->addWeek()->toDateString()]);
        $this->post($this->url, $this->data($values))->assertSessionHasErrors('received_on');
        $this->revoke(Permission::VIEW_INVENTORY_LOTS);
        $this->post($this->url, $this->data($values))->assertForbidden();
        $this->get($this->url)->assertInertia(fn (Assert $p) => $p->has('lots', 0)->where('usages.total', 0));
    }

    public function test_precision_and_protected_history_and_unavailable_actions(): void
    {
        foreach (['quantity_base' => ['0', '-1', '1.1', '0.00001'], 'unit_cost_snapshot' => ['-1', '1.23456', '1e3', '999999999999999.9999']] as $field => $values) {
            foreach ($values as $value) {
                $this->post($this->url, $this->data([$field => $value]))->assertSessionHasErrors($field);
            }
        }
        $row = $this->createDraft();
        $path = $this->url.'/'.$row->id;
        $this->put($path, $this->data(['status' => 'posted', 'posted_at' => now()]))->assertSessionHasErrors(['status', 'posted_at']);
        // Header authority alone cannot post without the linked line permissions.
        $this->patch($path.'/post')->assertForbidden();
        $this->patch($path.'/reverse')->assertSessionHasErrors(['status' => __('This action is invalid for the current usage status.')]);
        $this->assertDatabaseHas('treatment_material_usages', ['id' => $row->id, 'status' => 'draft', 'posted_at' => null]);
        $this->assertSame(1, AuditLog::where('entity_type', 'treatment_material_usage')->count());
        MeasurementUnit::factory()->create(['code' => 'box']);
        $this->rejectSql(fn () => $this->item->update(['base_unit_code' => 'box']));
        $this->rejectSql(fn () => $row->delete());
        foreach ([['quantity_base' => '0.5'], ['clinic_id' => 51], ['session_id' => 98765], ['status' => 'bogus'],
            ['status' => 'posted', 'posted_at' => now()], ['status' => 'reversed', 'posted_at' => now()]] as $change) {
            $this->rejectSql(fn () => DB::table('treatment_material_usages')->where('id', $row->id)->update($change));
        }
        foreach ([Permission::UPDATE_TREATMENT_MATERIAL_USAGES, Permission::POST_TREATMENT_MATERIAL_USAGES,
            Permission::REVERSE_TREATMENT_MATERIAL_USAGES, Permission::CREATE_TREATMENT_MATERIAL_USAGES] as $code) {
            $this->revoke($code);
        }
        $this->put($path, $this->data())->assertForbidden();
        $this->post($this->url, $this->data())->assertForbidden();
        $this->patch($path.'/post')->assertForbidden();
        $this->patch($path.'/reverse')->assertForbidden();
    }

    public function test_audit_failure_rolls_back_creation(): void
    {
        DB::statement("CREATE TRIGGER fail_usage_audit BEFORE INSERT ON audit_log_changes
            WHEN NEW.field = 'minor_units' BEGIN SELECT RAISE(ABORT, 'audit failed'); END");
        $this->withoutExceptionHandling();
        try {
            $this->post($this->url, $this->data());
            $this->fail('Expected an audit failure.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('audit failed', $error->getMessage());
            $this->assertDatabaseCount('treatment_material_usages', 0);
            $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'treatment_material_usage']);
        }
    }

    public function test_migration_seeding_and_search_filter_sort_pagination(): void
    {
        $migration = require database_path('migrations/inventory/2026_12_29_210000_create_treatment_material_usages_table.php');
        $migration->down();
        $this->get($this->url)->assertForbidden();
        $migration->up();
        $this->assertSame(['id', 'clinic_id', 'session_id', 'procedure_id', 'item_id', 'lot_id', 'stock_location_id',
            'quantity_base', 'unit_cost_snapshot', 'posted_at', 'status'], DB::getSchemaBuilder()->getColumnListing('treatment_material_usages'));
        DB::table('clinics')->where('id', 50)->update(['code' => 'DEMO-KABUL']);
        DB::table('treatment_sessions')->where('id', $this->session->id)->update(['clinical_notes' => 'Demo session note in progress (fictional).']);
        $this->seed(TreatmentMaterialUsageSeeder::class);
        $this->seed(TreatmentMaterialUsageSeeder::class);
        $this->assertDatabaseCount('treatment_material_usages', 1);
        TreatmentMaterialUsage::factory()->forSession($this->session)->count(25)->create(['item_id' => $this->item->id,
            'stock_location_id' => $this->location->id, 'quantity_base' => 2]);
        $this->get($this->url.'?q=mirror&sort=quantity_base&dir=desc&page=2&status=draft')
            ->assertInertia(fn (Assert $p) => $p->where('usages.total', 26)->where('usages.data.0.quantity_base', '1.0000'));
        $this->get($this->url.'?q=chair&status=posted')->assertInertia(fn (Assert $p) => $p->has('usages.data', 0));
        $this->assertSame([], DB::select('PRAGMA foreign_key_check(treatment_material_usages)'));
    }

    private function rejectSql(callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('Expected database protection');
        } catch (QueryException $error) {
            $this->assertStringContainsString('constraint', strtolower($error->getMessage()));
        }
    }
}
