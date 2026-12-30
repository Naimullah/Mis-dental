<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Clinics\Clinic;
use App\Models\Finance\InventoryCategory;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryLot;
use App\Models\Inventory\MeasurementUnit;
use App\Models\Inventory\StockLocation;
use App\Models\Inventory\StockTransaction;
use App\Models\Inventory\StockTransactionLine;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Inventory\InventoryItems;
use Database\Seeders\Inventory\StockTransactionLineSeeder;
use Database\Seeders\Inventory\StockTransactionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class StockTransactionLineTest extends TestCase
{
    use BuildsClinicUiAdmin,RefreshDatabase;

    private User $actor;

    private int $branch;

    private InventoryItem $item;

    private StockLocation $location;

    private string $base;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->actingAs($this->actor);
        $this->branch = DB::table('clinic_branches')->where('clinic_id', 50)->value('id');
        $this->base = "/clinics/50/branches/{$this->branch}/stock-transactions";
        $role = DB::table('roles')->where('code', 'clinic_admin')->value('id');
        foreach (Permission::where('code', 'like', 'clinic.stock_transaction%')->orWhere('code', Permission::VIEW_INVENTORY_LOTS)->pluck('id') as $id) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $id]);
        }
        MeasurementUnit::factory()->create(['code' => 'pcs', 'precision' => 0]);
        $this->item = InventoryItem::factory()->create(['clinic_id' => 50, 'sku' => 'MIRROR', 'base_unit_code' => 'pcs', 'lot_tracking' => false,
            'category_id' => InventoryCategory::factory()->create(['clinic_id' => 50])->id]);
        $this->location = StockLocation::factory()->forBranch(50, $this->branch)->create();
        $this->url = $this->draft();
    }

    private function draft(): string
    {
        return $this->base.'/'.StockTransaction::factory()->forBranch(50, $this->branch)->create()->id;
    }

    private function data(array $over = []): array
    {
        return $over + ['item_id' => $this->item->id, 'lot_id' => null, 'stock_location_id' => $this->location->id,
            'quantity_delta_base' => '3', 'unit_cost_snapshot' => '1.2350', 'expected_currency' => 'AFN'];
    }

    private function add(string $url, string $qty, array $over = []): StockTransactionLine
    {
        $this->post($url.'/lines', $this->data(['quantity_delta_base' => $qty] + $over))->assertRedirect()->assertSessionHasNoErrors();

        return StockTransactionLine::latest('id')->firstOrFail();
    }

    public function test_create_update_audit_rounding_and_search(): void
    {
        $line = $this->add($this->url, '-3');
        $path = $this->url.'/lines';
        $this->get($path.'?q=mirror&filter=out&sort=quantity_delta_base')->assertInertia(fn (Assert $p) => $p
            ->component('clinic/stock-transaction-lines/index')->where('lines.total', 1)->where('lines.data.0.total', '-3.71')
            ->where('lines.data.0.balance', '0')->where('lines.data.0.currency', 'AFN'));
        $this->put($path.'/'.$line->id, $this->data())->assertRedirect()->assertSessionHasNoErrors();
        $this->get($path.'?filter=out')->assertInertia(fn (Assert $p) => $p->where('lines.total', 0));
        $this->assertSame('3.0000', $line->refresh()->quantity_delta_base);
        $events = AuditLog::where('entity_type', 'stock_transaction_line')->orderBy('id')->get();
        $this->assertSame(['stock_transaction_line.created', 'stock_transaction_line.updated'], $events->pluck('action')->all());
        foreach ($events as $event) {
            $this->assertTrue(app(AuditTrail::class)->verify($event));
            foreach (DB::table('audit_log_changes')->where('audit_log_id', $event->id)->get() as $change) {
                $this->assertTrue(app(AuditTrail::class)->verifyChange((array) $change));
            }
        }
        foreach (['JPY' => ['4', 0], 'KWD' => ['3.705', 3]] as $code => [$expected,$places]) {
            DB::table('currencies')->insertOrIgnore(['code' => $code, 'english_name' => $code, 'minor_units' => $places, 'is_active' => true]);
            DB::table('clinic_branches')->where('id', $this->branch)->update(['currency_code' => $code]);
            $other = $this->draft();
            $this->add($other, '3', ['expected_currency' => $code]);
            $this->get($other.'/lines')->assertInertia(fn (Assert $p) => $p->where('lines.data.0.total', $expected));
        }
        $this->patch($this->url.'/post')->assertSessionHasErrors('status');
        $this->get($path)->assertInertia(fn (Assert $p) => $p->where('lines.data.0.total', '3.71')->where('lines.data.0.editable', false));
    }

    public function test_stock_references_freeze_the_unit_and_lot_tracking(): void
    {
        $this->add($this->url, '1');
        $role = DB::table('roles')->where('code', 'clinic_admin')->value('id');
        foreach (Permission::whereIn('code', [Permission::VIEW_INVENTORY_ITEMS, Permission::UPDATE_INVENTORY_ITEMS])->pluck('id') as $id) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $id]);
        }
        MeasurementUnit::factory()->create(['code' => 'box']);
        foreach (['lot_tracking' => true, 'base_unit_code' => 'box'] as $field => $value) {
            try {
                app(InventoryItems::class)->update($this->actor, Clinic::findOrFail(50), $this->item->id, [$field => $value]);
                self::fail('Expected item validation');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey($field, $error->errors());
            }
            $this->rejectSql(fn () => DB::table('inventory_items')->where('id', $this->item->id)->update([$field => $value]));
        }
    }

    public function test_atomic_issue_reversal_and_immutable_history(): void
    {
        $this->patch($this->url.'/post')->assertSessionHasErrors('status');
        $line = $this->add($this->url, '5');
        $this->patch($this->url.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->patch($this->url.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $path = $this->url.'/lines';
        $this->put($path.'/'.$line->id, $this->data())->assertSessionHasErrors('status');
        $this->post($path, $this->data())->assertSessionHasErrors('status');
        $this->rejectSql(fn () => $line->delete());
        $this->rejectSql(fn () => DB::table('stock_transaction_lines')->where('id', $line->id)->update(['quantity_delta_base' => 100]));
        $this->rejectSql(fn () => DB::table('stock_transactions')->where('id', $line->transaction_id)->update(['transaction_no' => 'OTHER']));
        $issue = $this->draft();
        $this->add($issue, '-3');
        $second = $this->add($issue, '-3');
        $this->patch($issue.'/post')->assertSessionHasErrors('status');
        $this->put($issue.'/lines/'.$second->id, $this->data(['quantity_delta_base' => '-1']))->assertSessionHasNoErrors();
        $this->patch($issue.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->get($path)->assertInertia(fn (Assert $p) => $p->where('lines.data.0.balance', '1')->where('abilities.editable', false));
        $this->patch($issue.'/reverse')->assertSessionHasErrors('reason');
        $this->patch($this->url.'/reverse', ['reason' => 'Return'])->assertSessionHasErrors('status');
        foreach ([$issue, $issue, $this->url] as $url) {
            $this->patch($url.'/reverse', ['reason' => 'Count corrected'])->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertDatabaseCount('stock_transactions', 4);
        $this->assertDatabaseCount('stock_transaction_lines', 6);
        $this->assertSame(4, AuditLog::where('action', 'stock_transaction.posted')->count());
        $this->get($path)->assertInertia(fn (Assert $p) => $p->where('lines.data.0.balance', '0'));
        $this->get($this->base)->assertInertia(fn (Assert $p) => $p->where('transactions.total', 2)->where('movement.view', true));
        $this->assertDatabaseHas('audit_log_changes', ['field' => 'reason', 'new_value' => 'Count corrected']);
    }

    public function test_lots_and_locations_are_separate_and_rechecked(): void
    {
        $this->item->update(['lot_tracking' => true, 'expiry_tracking' => true]);
        $lot = InventoryLot::factory()->forItem($this->item)->create(['received_on' => '2020-01-01', 'expiry_date' => '2099-12-01']);
        $second = StockLocation::factory()->forBranch(50, $this->branch)->create();
        $this->post($this->url.'/lines', $this->data())->assertSessionHasErrors('lot_id');
        $this->post($this->url.'/lines', $this->data(['lot_id' => $lot->id]))->assertSessionHasErrors('location_ids');
        foreach ([$second, $this->location] as $location) {
            DB::table('inventory_lot_locations')->insert(['clinic_id' => 50, 'stock_location_id' => $location->id, 'lot_id' => $lot->id]);
        }
        $this->add($this->url, '5', ['lot_id' => $lot->id]);
        $this->patch($this->url.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $other = $this->draft();
        $this->add($other, '-1', ['lot_id' => $lot->id, 'stock_location_id' => $second->id]);
        $this->patch($other.'/post')->assertSessionHasErrors('status');
        $issue = $this->draft();
        $this->add($issue, '-1', ['lot_id' => $lot->id]);
        $lot->update(['expiry_date' => '2021-12-01']);
        $this->patch($issue.'/post')->assertSessionHasErrors('expiry_date');
        DB::table('role_permissions')->where('permission_id', Permission::where('code', Permission::VIEW_INVENTORY_LOTS)->value('id'))->delete();
        $this->get($issue.'/lines')->assertForbidden();
        $this->patch($issue.'/post')->assertForbidden();
    }

    public function test_tenant_and_permission_guards(): void
    {
        $line = $this->add($this->url, '1');
        foreach (['quantity_delta_base' => ['0', '-0.00', '1.1', '1e2', '0.00001'], 'unit_cost_snapshot' => ['-1', '1.23456', '999999999999999.9999'],
            'clinic_id' => [51], 'transaction_id' => [22], 'posted_at' => [now()], 'item_id' => [9999], 'stock_location_id' => [555], 'lot_id' => [345]] as $key => $values) {
            foreach ($values as $value) {
                $this->post($this->url.'/lines', $this->data([$key => $value]))->assertSessionHasErrors($key);
            }
        }
        $this->put($this->draft().'/lines/'.$line->id, $this->data())->assertNotFound();
        foreach ([50, 51] as $clinic) {
            $this->ensureClinic($clinic);
            DB::table('clinics')->where('id', $clinic)->update(['status' => 'active']);
            $entity = DB::table('clinic_legal_entities')->where('clinic_id', $clinic)->value('id')
                ?? DB::table('clinic_legal_entities')->insertGetId([
                    'clinic_id' => $clinic, 'country_code' => 'AF', 'legal_name' => 'Other Ltd', 'registration_number' => 'TEST-51',
                    'registration_status' => 'registered', 'registered_at' => '2020-01-01', 'created_at' => now(), 'updated_at' => now(),
                ]);
            $branch = DB::table('clinic_branches')->insertGetId([
                'clinic_id' => $clinic, 'code' => 'OTHER', 'name' => 'Other', 'status' => 'active', 'time_zone' => 'Asia/Kabul',
                'is_main_branch' => $clinic === 51, 'country_iso2' => 'AF', 'currency_code' => 'AFN', 'default_locale_code' => 'en', 'legal_entity_id' => $entity,
            ]);
            $foreign = StockTransaction::factory()->forBranch($clinic, $branch)->create();
            $location = StockLocation::factory()->forBranch($clinic, $branch)->create();
            $foreignUrl = "/clinics/{$clinic}/branches/{$branch}/stock-transactions/{$foreign->id}/lines";
            $this->get($foreignUrl)->assertForbidden();
            $this->post($foreignUrl, $this->data())->assertForbidden();
            $this->put($foreignUrl.'/'.$line->id, $this->data())->assertForbidden();
            $this->get($this->base.'/'.$foreign->id.'/lines')->assertNotFound();
            $this->post($this->url.'/lines', $this->data(['stock_location_id' => $location->id]))->assertSessionHasErrors('stock_location_id');
            $this->rejectSql(fn () => DB::table('stock_transaction_lines')->where('id', $line->id)->update(['stock_location_id' => $location->id]));
        }
        $this->assertDatabaseCount('stock_transaction_lines', 1);
        DB::table('role_permissions')->whereIn('permission_id', Permission::where('code', 'like', 'clinic.stock_transaction_lines.%')->select('id'))->delete();
        $this->get($this->url.'/lines')->assertForbidden();
        $this->post($this->url.'/lines', $this->data())->assertForbidden();
        $this->patch($this->url.'/post')->assertForbidden();
    }

    public function test_audit_failure_cannot_leave_partial_lines(): void
    {
        DB::statement("CREATE TRIGGER stock_audit_failure BEFORE INSERT ON audit_log_changes WHEN NEW.field='quantity_delta_base'
            BEGIN SELECT RAISE(ABORT,'audit failed'); END");
        $this->withoutExceptionHandling();
        try {
            $this->post($this->url.'/lines', $this->data());
            $this->fail('Expected failure');
        } catch (QueryException $e) {
            $this->assertStringContainsString('audit failed', $e->getMessage());
        }
        $this->assertDatabaseCount('stock_transaction_lines', 0);
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'stock_transaction_line']);
    }

    public function test_schema_indexes_seed_and_pagination(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $sources = require database_path('migrations/inventory/2026_12_30_081000_integrate_stock_posting.php');
        $lines = require database_path('migrations/inventory/2026_12_30_080000_create_stock_transaction_lines_table.php');
        $sources->down();
        $lines->down();
        $this->get($this->url.'/lines')->assertForbidden();
        $lines->up();
        $sources->up();
        $this->assertSame(['id', 'clinic_id', 'transaction_id', 'item_id', 'lot_id', 'stock_location_id', 'quantity_delta_base', 'unit_cost_snapshot'],
            DB::getSchemaBuilder()->getColumnListing('stock_transaction_lines'));
        $this->assertCount(9, DB::select('PRAGMA foreign_key_list(stock_transaction_lines)'));
        $this->assertCount(6, DB::select('PRAGMA index_list(stock_transaction_lines)'));
        DB::table('clinics')->where('id', 50)->update(['code' => 'DEMO-KABUL']);
        $this->seed(StockTransactionSeeder::class);
        $this->seed(StockTransactionLineSeeder::class);
        $this->seed(StockTransactionLineSeeder::class);
        $this->assertDatabaseCount('stock_transaction_lines', 1);
        $header = StockTransaction::findOrFail(StockTransactionLine::firstOrFail()->transaction_id);
        StockTransactionLine::factory()->forTransaction($header)->count(25)->create(['item_id' => $this->item->id, 'stock_location_id' => $this->location->id]);
        $this->get($this->base.'/'.$header->id.'/lines?q=mirror&filter=in&page=2')->assertInertia(fn (Assert $p) => $p->where('lines.total', 26)->has('lines.data', 1));
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    private function rejectSql(callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('Expected a database constraint violation.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('constraint', strtolower($error->getMessage()));
        }
    }
}
