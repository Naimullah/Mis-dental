<?php

namespace Tests\Feature;

use App\Models\Audit\AuditLog;
use App\Models\Finance\InventoryCategory;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryLot;
use App\Models\Inventory\MeasurementUnit;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockLocation;
use App\Models\Inventory\StockTransaction;
use App\Models\Inventory\StockTransactionLine;
use App\Models\Permissions\Permission;
use App\Services\Audit\AuditTrail;
use App\Services\Inventory\StockBalances;
use Database\Seeders\Inventory\StockBalanceSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;
use Tests\TestCase;

final class StockBalanceTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private const MIGRATION = 'migrations/inventory/2026_12_30_180000_create_stock_balances_table.php';

    private int $branch;

    private InventoryItem $item;

    private StockLocation $location;

    private StockBalances $balances;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actingAs($this->clinicUiAdmin());
        $this->branch = DB::table('clinic_branches')->where('clinic_id', 50)->value('id');
        $role = DB::table('roles')->where('code', 'clinic_admin')->value('id');
        foreach (Permission::where('code', 'like', 'clinic.stock_transaction%')->orWhere('code', Permission::VIEW_INVENTORY_LOTS)->pluck('id') as $id) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $id]);
        }
        MeasurementUnit::factory()->create(['code' => 'ml', 'precision' => 4]);
        $this->item = InventoryItem::factory()->create(['clinic_id' => 50, 'base_unit_code' => 'ml',
            'category_id' => InventoryCategory::factory()->create(['clinic_id' => 50])->id]);
        $this->location = StockLocation::factory()->forBranch(50, $this->branch)->create();
        $this->balances = app(StockBalances::class);
    }

    private function draft(): string
    {
        $header = StockTransaction::factory()->forBranch(50, $this->branch)->create();

        return "/clinics/50/branches/{$this->branch}/stock-transactions/{$header->id}";
    }

    private function line(string $url, string $quantity, ?int $lot = null, ?int $location = null): void
    {
        $this->post($url.'/lines', ['item_id' => $this->item->id, 'lot_id' => $lot,
            'stock_location_id' => $location ?? $this->location->id, 'quantity_delta_base' => $quantity,
            'unit_cost_snapshot' => '1.0000', 'expected_currency' => 'AFN'])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function postStock(string $url): void
    {
        $this->patch($url.'/post')->assertRedirect()->assertSessionHasNoErrors();
    }

    private function rejected(callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('Expected database rejection');
        } catch (QueryException $error) {
            $this->assertStringContainsString('constraint', strtolower($error->getMessage()));
        }
    }

    public function test_shipping_and_receiving_six_units_preserves_lot_and_cost_once(): void
    {
        $role = DB::table('roles')->where('code', 'clinic_admin')->value('id');
        foreach (Permission::where('code', 'like', 'clinic.stock_transfers.%')->pluck('id') as $id) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $id]);
        }
        $this->item->update(['lot_tracking' => true]);
        $target = StockLocation::factory()->forBranch(50, $this->branch)->create();
        $lot = InventoryLot::factory()->forItem($this->item)->create();
        DB::table('inventory_lot_locations')->insert(['clinic_id' => 50, 'stock_location_id' => $this->location->id, 'lot_id' => $lot->id]);
        $opening = $this->draft();
        $this->line($opening, '20', $lot->id);
        $this->postStock($opening);
        $base = "/clinics/50/branches/{$this->branch}/stock-transfers";
        $this->post($base, ['transfer_no' => 'TR-1', 'from_location_id' => $this->location->id, 'to_location_id' => $target->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $url = $base.'/'.DB::table('stock_transfers')->sole()->id;
        $line = ['item_id' => $this->item->id, 'lot_id' => $lot->id, 'quantity_base' => '6'];
        $this->post($url.'/items', ['quantity_base' => '21'] + $line)->assertSessionHasErrors('quantity_base');
        $this->get($base)->assertInertia(fn ($page) => $page->where('transfers.data.0.available.0.lot_id', $lot->id));
        $this->post($url.'/items', $line)->assertRedirect()->assertSessionHasNoErrors();
        $this->get($base)->assertInertia(fn ($page) => $page->where('transfers.data.0.items.0.quantity', '6'));
        $this->post($url.'/items', $line)->assertSessionHasErrors('quantity_base');
        $this->patch($url.'/ship')->assertSessionHasErrors('status');
        $this->patch($url.'/approve')->assertRedirect()->assertSessionHasNoErrors();
        $this->patch($url.'/receive')->assertSessionHasErrors('status');
        $this->patch($url.'/ship')->assertRedirect()->assertSessionHasNoErrors();
        $this->patch($url.'/ship')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('14.0000', StockBalance::sole()->quantity_base);
        $this->patch($url.'/cancel')->assertSessionHasErrors('status');
        $this->patch($url.'/receive')->assertRedirect()->assertSessionHasNoErrors();
        $this->patch($url.'/receive')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('stock_transfers', ['status' => 'received']);
        $this->assertDatabaseHas('stock_balances', ['stock_location_id' => $target->id, 'lot_id' => $lot->id, 'quantity_base' => 6]);
        $this->assertDatabaseCount('stock_transactions', 3);
        $this->assertDatabaseCount('stock_transaction_lines', 3);
        $this->assertSame(0, $this->balances->rebuild(50));
        $this->assertSame([], DB::select('pragma foreign_key_check'));
    }

    public function test_posting_retries_and_reversals_match_the_ledger_exactly(): void
    {
        $opening = $this->draft();
        $this->line($opening, '0.1001');
        $this->line($opening, '0.2');
        $this->line($this->draft(), '900');
        $this->assertSame(0, $this->balances->rebuild(50));
        $this->assertDatabaseCount('stock_balances', 0);
        $this->postStock($opening);
        $this->assertSame('0.3001', StockBalance::sole()->quantity_base);
        $initial = StockBalance::sole()->getAttributes();
        $this->travel(2)->minutes();
        $this->postStock($opening);
        $this->assertSame(0, $this->balances->rebuild(50));
        $this->assertSame($initial, StockBalance::sole()->getAttributes());

        $issue = $this->draft();
        $this->line($issue, '-0.0001');
        $this->postStock($issue);
        $this->assertSame('0.3000', StockBalance::sole()->quantity_base);
        $this->assertNotSame($initial['updated_at'], StockBalance::sole()->getRawOriginal('updated_at'));
        $this->patch($opening.'/reverse', ['reason' => 'Too early'])->assertSessionHasErrors('status');
        $this->assertSame('0.3000', StockBalance::sole()->quantity_base);
        foreach ([$issue, $issue, $opening] as $url) {
            $this->patch($url.'/reverse', ['reason' => 'Correction'])->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertSame('0.0000', StockBalance::sole()->quantity_base);
        $this->assertSame(0, $this->balances->rebuild(50));
        $this->assertDatabaseMissing('audit_logs', ['action' => 'stock_balance.rebuilt']);
    }

    public function test_rebuild_backfills_preexisting_history_repairs_drift_and_is_audited(): void
    {
        $migration = require database_path(self::MIGRATION);
        $migration->down();
        $this->assertFalse(Schema::hasTable('stock_balances'));
        $url = $this->draft();
        $this->line($url, '8.3001');
        $this->postStock($url);
        $migration->up();
        $this->assertSame(1, $this->balances->rebuild(50));
        $this->assertSame('8.3001', StockBalance::sole()->quantity_base);

        // Simulate drift outside the application. The cache must never authorize an overdraft.
        DB::table('stock_balances')->where('clinic_id', 50)->update(['quantity_base' => 99]);
        $issue = $this->draft();
        $this->line($issue, '-9');
        $this->patch($issue.'/post')->assertSessionHasErrors('status');
        $this->ensureClinic(51);
        $this->assertSame(0, $this->balances->rebuild(51));
        $this->assertSame('99.0000', StockBalance::sole()->quantity_base);
        $this->assertSame(1, $this->balances->rebuild(50));
        $this->assertSame('8.3001', StockBalance::sole()->quantity_base);
        $this->assertSame(0, $this->balances->rebuild(50));
        $events = AuditLog::where(['clinic_id' => 50, 'action' => 'stock_balance.rebuilt'])->get();
        $this->assertCount(2, $events);
        foreach ($events as $event) {
            $this->assertTrue(app(AuditTrail::class)->verify($event));
            $change = DB::table('audit_log_changes')->where('audit_log_id', $event->id)->sole();
            $this->assertTrue(app(AuditTrail::class)->verifyChange((array) $change));
            $this->assertSame('8.3001', $change->new_value);
        }
    }

    public function test_lots_locations_and_their_assignments_remain_distinct(): void
    {
        $this->item->update(['lot_tracking' => true]);
        $second = StockLocation::factory()->forBranch(50, $this->branch)->create();
        $one = InventoryLot::factory()->forItem($this->item)->create();
        $two = InventoryLot::factory()->forItem($this->item)->create();
        $url = $this->draft();
        foreach ([[$one->id, $this->location->id, '1'], [$one->id, $second->id, '2'], [$two->id, $this->location->id, '3']] as [$lot, $location, $quantity]) {
            DB::table('inventory_lot_locations')->insert(['clinic_id' => 50, 'stock_location_id' => $location, 'lot_id' => $lot]);
            $this->line($url, $quantity, $lot, $location);
        }
        $this->postStock($url);
        $this->assertDatabaseCount('stock_balances', 3);
        $before = DB::table('stock_balances')->orderBy('stock_location_id')->orderBy('lot_id')->get()->toArray();
        $this->assertEquals([1, 3, 2], array_column($before, 'quantity_base'));
        DB::table('stock_balances')->where('clinic_id', 50)->update(['quantity_base' => 9]);
        $this->assertSame(3, $this->balances->rebuild(50));
        $this->assertSame(0, $this->balances->rebuild(50));
        $this->assertEquals([1, 3, 2], DB::table('stock_balances')->orderBy('stock_location_id')->orderBy('lot_id')->pluck('quantity_base')->all());
        $base = (array) $before[0];
        foreach ([[], ['lot_id' => null], ['stock_location_id' => $second->id, 'lot_id' => $two->id]] as $override) {
            $this->rejected(fn () => DB::table('stock_balances')->insert($override + $base));
        }
        $other = InventoryItem::factory()->create(['clinic_id' => 50, 'base_unit_code' => 'ml',
            'category_id' => $this->item->category_id, 'lot_tracking' => true]);
        $this->rejected(fn () => DB::table('stock_balances')->insert(['item_id' => $other->id] + $base));
        DB::table('role_permissions')->insertOrIgnore([
            'role_id' => DB::table('roles')->where('code', 'clinic_admin')->value('id'),
            'permission_id' => Permission::where('code', Permission::UPDATE_INVENTORY_LOTS)->value('id'),
        ]);
        $this->put('/clinic/50/inventory-lots/'.$one->id, ['location_ids' => [$second->id]])->assertSessionHasErrors('location_ids');
        $this->assertDatabaseCount('inventory_lot_locations', 3);
    }

    public function test_database_guards_and_protected_history(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame(['clinic_id', 'stock_location_id', 'item_id', 'lot_id', 'quantity_base', 'updated_at'], Schema::getColumnListing('stock_balances'));
        $this->assertCount(2, DB::select("SELECT * FROM pragma_index_list('stock_balances') WHERE partial=1 AND \"unique\"=1"));
        $url = $this->draft();
        $this->line($url, '4');
        $this->postStock($url);
        $base = StockBalance::sole()->getAttributes();
        $this->ensureClinic(51);
        $foreign = InventoryItem::factory()->create(['clinic_id' => 51, 'base_unit_code' => 'ml',
            'category_id' => InventoryCategory::factory()->create(['clinic_id' => 51])->id]);
        $this->rejected(fn () => DB::table('stock_balances')->insert($base));
        $this->rejected(fn () => DB::table('stock_balances')->insert(['item_id' => $foreign->id] + $base));
        $this->rejected(fn () => DB::table('stock_balances')->insert(['clinic_id' => 51, 'item_id' => $foreign->id] + $base));
        $this->rejected(fn () => DB::table('stock_balances')->delete());
        $this->rejected(fn () => DB::statement('INSERT OR REPLACE INTO stock_balances SELECT * FROM stock_balances'));
        foreach ([['quantity_base' => -1], ['quantity_base' => 0.00001], ['quantity_base' => 100000000000000],
            ['quantity_base' => 'invalid'], ['updated_at' => 'bad'], ['clinic_id' => 51]] as $change) {
            $this->rejected(fn () => DB::table('stock_balances')->update($change));
        }
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
        $this->expectException(RuntimeException::class);
        (require database_path(self::MIGRATION))->down();
    }

    public function test_missing_ledger_cannot_zero_a_balance(): void
    {
        $url = $this->draft();
        $this->line($url, '3');
        $this->postStock($url);
        Schema::rename('stock_transaction_lines', 'offline_stock_lines');
        try {
            $this->balances->rebuild(50);
            $this->fail('A rebuild needs the posted ledger.');
        } catch (LogicException $error) {
            $this->assertStringContainsString('ledger', $error->getMessage());
        } finally {
            Schema::rename('offline_stock_lines', 'stock_transaction_lines');
        }
        $this->assertSame('3.0000', StockBalance::sole()->quantity_base);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'stock_balance.rebuilt']);
    }

    public function test_zero_balance_survives_rebuild_and_unit_precision_is_enforced(): void
    {
        MeasurementUnit::factory()->create(['code' => 'box', 'precision' => 0]);
        $this->item->update(['base_unit_code' => 'box']);
        $url = $this->draft();
        $this->line($url, '1');
        $this->line($url, '-1');
        $this->postStock($url);
        $this->assertSame('0.0000', StockBalance::sole()->quantity_base);
        $this->rejected(fn () => DB::table('stock_balances')->update(['quantity_base' => '0.25']));
        DB::table('stock_balances')->update(['quantity_base' => 5]);
        $this->assertSame(1, $this->balances->rebuild(50));
        $this->assertSame('0.0000', StockBalance::sole()->quantity_base);
        $this->assertSame(0, $this->balances->rebuild(50));
    }

    public function test_balance_failure_rolls_back_posting_and_audit(): void
    {
        $url = $this->draft();
        $this->line($url, '4');
        DB::statement("CREATE TRIGGER reject_balance BEFORE INSERT ON stock_balances BEGIN SELECT RAISE(ABORT,'write failure'); END");
        $this->withoutExceptionHandling();
        $this->rejected(fn () => $this->patch($url.'/post'));
        $this->assertDatabaseCount('stock_balances', 0);
        $this->assertDatabaseHas('stock_transactions', ['id' => basename($url), 'posted_at' => null]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'stock_transaction.posted']);
    }

    public function test_demo_seeder_repairs_only_demo_clinics_and_rolls_back_on_audit_failure(): void
    {
        $url = $this->draft();
        $this->line($url, '7');
        $this->postStock($url);
        DB::table('stock_balances')->update(['quantity_base' => 1]);
        $this->seed(StockBalanceSeeder::class);
        $this->assertSame('1.0000', StockBalance::sole()->quantity_base);
        DB::table('clinics')->where('id', 50)->update(['code' => 'DEMO-KABUL']);
        DB::statement("CREATE TRIGGER reject_balance_audit BEFORE INSERT ON audit_logs WHEN NEW.action='stock_balance.rebuilt'
            BEGIN SELECT RAISE(ABORT,'audit failure'); END");
        $this->rejected(fn () => $this->balances->rebuild(50));
        $this->assertSame('1.0000', StockBalance::sole()->quantity_base);
        DB::statement('DROP TRIGGER reject_balance_audit');
        $this->seed(StockBalanceSeeder::class);
        $this->seed(StockBalanceSeeder::class);
        $this->assertSame('7.0000', StockBalance::sole()->quantity_base);
        $this->assertSame(1, AuditLog::where('action', 'stock_balance.rebuilt')->count());
    }

    public function test_model_is_read_only_and_no_direct_routes_or_page_exist(): void
    {
        $url = $this->draft();
        $this->line($url, '1');
        $snapshot = StockBalance::factory()->forLine(StockTransactionLine::sole())->make();
        $this->assertSame($this->item->id, $snapshot->item_id);
        foreach (['save', 'delete', 'increment', 'decrement'] as $action) {
            try {
                $snapshot->{$action}(...(in_array($action, ['save', 'delete'], true) ? [] : ['quantity_base']));
                $this->fail('Expected read-only model');
            } catch (LogicException $e) {
                $this->assertStringContainsString('stock balance', strtolower($e->getMessage()));
            }
        }
        foreach (Route::getRoutes() as $route) {
            if (preg_match('/stock[-_]?balances?/i', $route->uri().' '.$route->getName().' '.$route->getActionName())) {
                $this->fail('Direct stock balance route: '.$route->uri());
            }
        }
        $this->assertDirectoryDoesNotExist(resource_path('js/pages/clinic/stock-balances'));
    }
}
