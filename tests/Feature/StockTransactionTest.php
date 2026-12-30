<?php

namespace Tests\Feature;

use App\Enums\StockTransactionType;
use App\Models\Audit\AuditLog;
use App\Models\Inventory\StockTransaction;
use App\Models\Permissions\Permission;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use Database\Seeders\Inventory\StockTransactionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class StockTransactionTest extends TestCase
{
    use BuildsClinicUiAdmin, RefreshDatabase;

    private User $actor;

    private int $branch;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->actor = $this->clinicUiAdmin();
        $this->actingAs($this->actor);
        $this->branch = DB::table('clinic_branches')->where('clinic_id', 50)->value('id');
        $this->base = "/clinics/50/branches/{$this->branch}/stock-transactions";
        $role = DB::table('roles')->where(['scope' => 'clinic', 'code' => 'clinic_admin'])->value('id');
        foreach (Permission::where('code', 'like', 'clinic.stock_transactions.%')->pluck('id') as $id) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $id]);
        }
    }

    private function draft(): StockTransaction
    {
        $this->post($this->base, ['transaction_no' => '  adj-01  '])->assertRedirect()->assertSessionHasNoErrors();

        return StockTransaction::where('transaction_no', 'ADJ-01')->firstOrFail();
    }

    public function test_create_and_correct_draft_number_with_signed_audit(): void
    {
        $row = $this->draft();
        $this->assertSame(StockTransactionType::Adjustment, $row->transaction_type);
        $this->assertSame(50, $row->clinic_id);
        $this->assertSame($this->branch, $row->branch_id);
        $this->assertNull($row->posted_at);
        $this->assertNull($row->posted_by);
        $this->get($this->base)->assertOk()->assertInertia(fn (Assert $p) => $p->component('clinic/stock-transactions/index')
            ->where('transactions.data.0.transaction_no', 'ADJ-01')->where('transactions.data.0.transaction_type', 'adjustment')
            ->missing('transactions.data.0.treatment_usage_id')->where('abilities.update', true));
        foreach (['adj-02', ' ADJ-02 '] as $number) {
            $this->put($this->base.'/'.$row->id, ['transaction_no' => $number])->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertSame('ADJ-02', $row->refresh()->transaction_no);
        $events = AuditLog::where('entity_type', 'stock_transaction')->orderBy('id')->get();
        $this->assertSame(['stock_transaction.created', 'stock_transaction.updated'], $events->pluck('action')->all());
        foreach ($events as $event) {
            $this->assertTrue(app(AuditTrail::class)->verify($event));
            $this->assertSame($this->actor->id, $event->actor_id);
            $this->assertSame(50, $event->clinic_id);
            foreach (DB::table('audit_log_changes')->where('audit_log_id', $event->id)->get() as $change) {
                $this->assertTrue(app(AuditTrail::class)->verifyChange((array) $change));
            }
        }
        $this->assertDatabaseHas('audit_log_changes', ['audit_log_id' => $events->first()->id, 'field' => 'transaction_type',
            'old_value' => null, 'new_value' => 'adjustment']);
        $this->assertDatabaseHas('audit_log_changes', ['audit_log_id' => $events->last()->id, 'field' => 'transaction_no',
            'old_value' => 'ADJ-01', 'new_value' => 'ADJ-02']);
    }

    public function test_reserved_links_actor_posting_and_noncanonical_numbers_rejected(): void
    {
        $row = $this->draft();
        $path = $this->base.'/'.$row->id;
        foreach (['', " \t", 'AdJ-01', str_repeat('N', 41), "ABC\u{202E}12"] as $number) {
            $this->post($this->base, ['transaction_no' => $number])->assertSessionHasErrors('transaction_no');
        }
        foreach (['clinic_id' => 51, 'branch_id' => 3, 'transaction_type' => 'goods_receipt', 'goods_receipt_id' => 6,
            'transfer_id' => 7, 'treatment_usage_id' => 8, 'reversal_of_id' => $row->id, 'posted_at' => now(),
            'posted_by' => $this->actor->id, 'status' => 'posted', 'lines' => [], 'deleted_at' => null] as $field => $value) {
            $data = ['transaction_no' => 'OTHER', $field => $value];
            $this->post($this->base, $data)->assertSessionHasErrors($field);
            $this->put($path, $data)->assertSessionHasErrors($field);
        }
        // Header authority alone cannot post without the linked line permissions.
        $this->patch($path.'/post')->assertForbidden();
        $this->patch($path.'/reverse')->assertSessionHasErrors(['status' => __('This action is invalid for the current transaction.')]);
        $this->delete($path)->assertStatus(405);
        $this->assertDatabaseCount('stock_transactions', 1);
        $this->assertSame(1, AuditLog::where('entity_type', 'stock_transaction')->count());
        $this->assertNull($row->refresh()->posted_at);
    }

    public function test_database_protects_identity_numbers_sources_and_history(): void
    {
        $row = $this->draft();
        $other = StockTransaction::factory()->forBranch(50, $this->branch)->create(['transaction_no' => 'ADJ-02']);
        $this->rejectSql(fn () => $row->delete());
        $this->rejectSql(fn () => DB::statement('INSERT OR REPLACE INTO stock_transactions (clinic_id,branch_id,transaction_no,transaction_type) VALUES (50,?,?,?)',
            [$this->branch, 'ADJ-01', 'adjustment']));
        $this->rejectSql(fn () => DB::statement('UPDATE OR REPLACE stock_transactions SET transaction_no=? WHERE id=?', ['ADJ-01', $other->id]));
        foreach ([['transaction_no' => 'adJ'], ['transaction_no' => ' '], ['transaction_no' => str_repeat('X', 41)],
            ['transaction_no' => 'ADJ-02'], ['id' => 789], ['clinic_id' => 51], ['branch_id' => 999],
            ['transaction_type' => 'unknown'], ['transfer_id' => 22], ['goods_receipt_id' => 99], ['treatment_usage_id' => 9],
            ['reversal_of_id' => $row->id], ['posted_at' => now()], ['posted_by' => $this->actor->id],
            ['posted_at' => now(), 'posted_by' => $this->actor->id]] as $change) {
            $this->rejectSql(fn () => DB::table('stock_transactions')->where('id', $row->id)->update($change));
        }
        foreach (StockTransactionType::cases() as $type) {
            $this->rejectSql(fn () => StockTransaction::factory()->forBranch(50, $this->branch)->create([
                'transaction_type' => $type, 'posted_at' => now(), 'posted_by' => $this->actor->id]));
        }
        $this->assertDatabaseCount('stock_transactions', 2);
        $this->assertSame('ADJ-01', $row->refresh()->transaction_no);
    }

    public function test_denies_unassigned_branches_and_other_clinics_and_prevents_cross_linking(): void
    {
        $own = $this->draft();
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
            $foreign = StockTransaction::factory()->forBranch($clinic, $branch)->create(['transaction_no' => $clinic === 51 ? 'ADJ-01' : 'ADJ-02']);
            $url = "/clinics/{$clinic}/branches/{$branch}/stock-transactions";
            $this->get($url)->assertForbidden();
            $this->post($url, ['transaction_no' => 'NEW'])->assertForbidden();
            $this->put($url.'/'.$foreign->id, ['transaction_no' => 'NEW'])->assertForbidden();
            $this->put($this->base.'/'.$foreign->id, ['transaction_no' => 'NEW'])->assertNotFound();
            $this->patch($this->base.'/'.$foreign->id.'/post')->assertNotFound();
            $this->post($this->base, ['transaction_no' => 'NEW', 'reversal_of_id' => $foreign->id])->assertSessionHasErrors('reversal_of_id');
            if ($clinic === 51) {
                $this->rejectSql(fn () => StockTransaction::factory()->forBranch(50, $branch)->create());
            }
        }
        $this->put($this->base.'/'.$own->id, ['transaction_no' => 'adj-02'])->assertSessionHasErrors('transaction_no');
        $this->get($this->base)->assertInertia(fn (Assert $p) => $p->where('transactions.total', 1));
        $this->get($this->base.'?q=ADJ-02')->assertInertia(fn (Assert $p) => $p->where('transactions.total', 0));
    }

    public function test_view_and_each_write_permission_are_required(): void
    {
        $path = $this->base.'/'.$this->draft()->id;
        $permission = Permission::where('code', Permission::VIEW_STOCK_TRANSACTIONS)->value('id');
        DB::table('role_permissions')->whereIn('permission_id', Permission::where('code', 'like', 'clinic.stock_transactions.%')
            ->where('id', '!=', $permission)->select('id'))->delete();
        $this->get($this->base)->assertInertia(fn (Assert $p) => $p->where('abilities.update', false)->where('abilities.post', false));
        $this->post($this->base)->assertForbidden();
        $this->put($path)->assertForbidden();
        $this->patch($path.'/post')->assertForbidden();
        $this->patch($path.'/reverse')->assertForbidden();
        DB::table('role_permissions')->where('permission_id', $permission)->delete();
        $this->get($this->base)->assertForbidden()->assertInertia(fn (Assert $p) => $p->component('errors/forbidden')->missing('transactions'));
    }

    public function test_audit_failure_rolls_back_create_and_update(): void
    {
        $row = $this->draft();
        DB::statement("CREATE TRIGGER reject_stock_audit BEFORE INSERT ON audit_log_changes WHEN NEW.field = 'transaction_no'
            BEGIN SELECT RAISE(ABORT, 'audit failed'); END");
        $this->withoutExceptionHandling();
        foreach (['post' => $this->base, 'put' => $this->base.'/'.$row->id] as $method => $url) {
            try {
                $this->{$method}($url, ['transaction_no' => 'CHANGE']);
                $this->fail('Expected an audit failure');
            } catch (QueryException $error) {
                $this->assertStringContainsString('audit failed', $error->getMessage());
            }
            $this->assertSame('ADJ-01', $row->refresh()->transaction_no);
            $this->assertDatabaseCount('stock_transactions', 1);
            $this->assertSame(1, AuditLog::where('entity_type', 'stock_transaction')->count());
        }
    }

    public function test_migration_foreign_keys_seeding_search_sort_filters_and_pagination(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $migration = require database_path('migrations/inventory/2026_12_29_220000_create_stock_transactions_table.php');
        $migration->down();
        $this->get($this->base)->assertForbidden();
        $migration->up();
        $this->assertSame(['id', 'clinic_id', 'transaction_no', 'transaction_type', 'branch_id', 'goods_receipt_id', 'transfer_id',
            'treatment_usage_id', 'posted_at', 'posted_by', 'reversal_of_id'], DB::getSchemaBuilder()->getColumnListing('stock_transactions'));
        $keys = collect(DB::select('PRAGMA foreign_key_list(stock_transactions)'))->groupBy('id');
        $this->assertCount(7, $keys);
        $this->assertCount(5, $keys->filter(fn ($key) => $key->count() === 2 && $key[0]->from === 'clinic_id'));
        DB::table('clinics')->where('id', 50)->update(['code' => 'DEMO-KABUL']);
        $this->seed(StockTransactionSeeder::class);
        $this->seed(StockTransactionSeeder::class);
        $this->assertDatabaseCount('stock_transactions', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'stock_transaction.seeded']);
        foreach (range(1, 26) as $n) {
            StockTransaction::factory()->forBranch(50, $this->branch)->create(['transaction_no' => sprintf('TEST_%02d', $n)]);
        }
        $this->get($this->base.'?q=test_&sort=transaction_no&dir=asc&page=2&status=draft')
            ->assertInertia(fn (Assert $p) => $p->where('transactions.total', 26)->where('transactions.data.0.transaction_no', 'TEST_26'));
        $this->get($this->base.'?q=%25')->assertInertia(fn (Assert $p) => $p->where('transactions.total', 0));
        $this->get($this->base.'?status=posted')->assertInertia(fn (Assert $p) => $p->where('transactions.total', 0));
        $this->assertSame([], DB::select('PRAGMA foreign_key_check(stock_transactions)'));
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
