<?php

namespace Tests\Feature;

use App\Models\Branches\ClinicBranch;
use App\Models\Clinics\Clinic;
use App\Models\Users\User;
use App\Services\Audit\AuditTrail;
use App\Services\Inventory\StockTransactionLines;
use App\Services\Inventory\StockTransactions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class StockPostingPostgresTest extends TestCase
{
    private User $actor;

    private Clinic $clinic;

    private ClinicBranch $branch;

    public function test_overlapping_stock_writers_on_disposable_postgres(): void
    {
        if (! getenv('STOCK164_PG_DIR')) {
            $this->markTestSkipped('Requires a dedicated approved stock164 PostgreSQL cluster.');
        }
        $this->assertFalse(app()->configurationIsCached());
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $directory = realpath(getenv('STOCK164_PG_DIR'));
        $this->assertIsString($directory);
        $this->assertMatchesRegularExpression('/^stock164-[a-f0-9]{32}$/', basename(dirname($directory)));
        $worker = getenv('STOCK164_WORKER');
        $schema = $worker ? getenv('STOCK164_SCHEMA') : 'stock164_'.bin2hex(random_bytes(8));
        $this->assertMatchesRegularExpression('/^stock164_[a-f0-9]{16}$/', $schema);
        config(['database.connections.stock164' => [
            'driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => (int) getenv('STOCK164_PG_PORT'),
            'database' => 'postgres', 'username' => 'stock164_test', 'password' => getenv('STOCK164_PG_PASSWORD'),
            'charset' => 'utf8', 'search_path' => $schema,
        ]]);
        DB::setDefaultConnection('stock164');
        $created = false;
        try {
            $this->assertSame($directory, realpath(DB::scalar('SHOW data_directory')));
            $this->assertSame('stock164_test', DB::scalar('SELECT current_user'));
            if (! $worker) {
                DB::statement("CREATE SCHEMA $schema");
                $created = true;
            }
            $this->assertSame($schema, DB::scalar('SELECT current_schema()'));
            DB::statement("SET lock_timeout='40s'");
            if (! $worker) {
                $this->parents();
                $headers = require database_path('migrations/inventory/2026_12_29_220000_create_stock_transactions_table.php');
                $lines = require database_path('migrations/inventory/2026_12_30_080000_create_stock_transaction_lines_table.php');
                $headers->up();
                $lines->up();
                $sources = require database_path('migrations/inventory/2026_12_30_081000_integrate_stock_posting.php');
                $sources->up();
                $sources->down();
                $lines->down();
                $lines->up();
                $sources->up();
            }
            $this->actor = User::findOrFail(1);
            $this->clinic = Clinic::findOrFail(1);
            $this->branch = ClinicBranch::findOrFail(1);
            if ($worker) {
                DB::statement("SET application_name='stock164_worker'");
                $id = (int) getenv('STOCK164_ISSUE');
                if ($worker === 'edit') {
                    $line = DB::table('stock_transaction_lines')->where('transaction_id', $id)->first();
                    $this->reject(fn () => $this->line($id, $line->item_id, '-2', $line->id), 'Only draft adjustments can be edited.');
                } else {
                    $this->reject(fn () => $this->postStock($id));
                }

                return;
            }
            foreach ([1, 2] as $item) {
                $opening = $this->draft($item, '5');
                $winner = $this->draft($item, '-2', '-2');
                $loser = $this->draft($item, '-4');
                $this->reject(fn () => $this->postStock($loser));
                $this->overlap($schema, $opening, $opening, 'edit');
                $this->balance($item, 5);
                $this->overlap($schema, $winner, $loser, 'issue');
                $this->postStock($winner);
                $this->balance($item, 1);
                $this->guarded(fn () => DB::table('stock_transaction_lines')->where('transaction_id', $winner)->update(['quantity_delta_base' => 100]));
                $this->guarded(fn () => DB::table('stock_transactions')->where('id', $winner)->delete());
                $this->guarded(function () use ($loser) {
                    app(AuditTrail::class)->record('stock_transaction.posted', 'stock_transaction', $loser, $this->actor, clinicId: 1);
                    DB::table('stock_transactions')->where('id', $loser)->update(['posted_at' => now(), 'posted_by' => 1]);
                });
                $this->assertNull(DB::table('stock_transactions')->find($loser)->posted_at);
                foreach ([$winner => 1, $loser => 0] as $id => $count) {
                    $this->assertSame($count, DB::table('audit_logs')->where('action', 'stock_transaction.posted')->where('entity_id', (string) $id)->count());
                }
                $this->reject(fn () => $this->reverse($opening));
                $this->assertFalse(DB::table('stock_transactions')->where('reversal_of_id', $opening)->exists());
                $this->reverse($winner);
                $this->reverse($winner);
                $this->balance($item, 5);
            }
        } finally {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            if ($created) {
                DB::statement("DROP SCHEMA $schema CASCADE");
            }
            DB::purge('stock164');
            DB::setDefaultConnection('sqlite');
        }
    }

    private function overlap(string $schema, int $first, int $second, string $mode): void
    {
        DB::beginTransaction();
        $this->postStock($first);
        $process = proc_open([PHP_BINARY, base_path('vendor/phpunit/phpunit/phpunit'), '--do-not-cache-result', '--fail-on-skipped', __FILE__],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, base_path(), array_merge(getenv(), [
                'STOCK164_SCHEMA' => $schema, 'STOCK164_ISSUE' => (string) $second, 'STOCK164_WORKER' => $mode,
            ]));
        $this->assertIsResource($process);
        try {
            $deadline = microtime(true) + 30;
            do {
                DB::select('SELECT pg_stat_clear_snapshot()');
                $blocked = DB::scalar("SELECT count(*) FROM pg_stat_activity WHERE application_name='stock164_worker'
                    AND wait_event_type='Lock' AND pg_backend_pid()=ANY(pg_blocking_pids(pid))");
                if ($blocked || ! proc_get_status($process)['running']) {
                    break;
                }
                usleep(50000);
            } while (microtime(true) < $deadline);
            DB::commit();
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $exit = proc_close($process);
        }
        $this->assertSame(1, $blocked, "No overlapping $mode observed. ".$output);
        $this->assertSame(0, $exit, $output);
    }

    private function guarded(callable $attempt): void
    {
        try {
            DB::transaction($attempt);
            self::fail('Expected database rejection');
        } catch (QueryException $error) {
            $this->assertSame('23514', $error->getCode(), $error->getMessage());
        }
    }

    private function reject(callable $action, string $message = 'Insufficient stock at this location or lot.'): void
    {
        try {
            $action();
            self::fail('Expected validation failure');
        } catch (ValidationException $e) {
            $this->assertSame(['status' => [__($message)]], $e->errors());
        }
    }

    private function balance(int $item, int $expected): void
    {
        $this->assertSame($expected.'.0000', DB::scalar('SELECT sum(d.quantity_delta_base) FROM stock_transaction_lines d
            JOIN stock_transactions h ON h.id=d.transaction_id WHERE h.posted_at IS NOT NULL AND d.item_id=?', [$item]));
    }

    private function draft(int $item, string ...$quantities): int
    {
        $id = DB::table('stock_transactions')->insertGetId(['clinic_id' => 1, 'branch_id' => 1, 'transaction_type' => 'adjustment', 'transaction_no' => strtoupper(bin2hex(random_bytes(8)))]);
        foreach ($quantities as $quantity) {
            $this->line($id, $item, $quantity);
        }

        return $id;
    }

    private function line(int $id, int $item, string $quantity, ?int $line = null): void
    {
        app(StockTransactionLines::class)->save($this->actor, $this->clinic, $this->branch, $id, [
            'expected_currency' => 'AFN', 'quantity_delta_base' => $quantity, 'item_id' => $item,
            'lot_id' => $item === 2 ? 1 : null, 'stock_location_id' => 1, 'unit_cost_snapshot' => '1.00',
        ], $line);
    }

    private function postStock(int $id): void
    {
        app(StockTransactions::class)->post($this->actor, $this->clinic, $this->branch, $id);
    }

    private function reverse(int $id): void
    {
        app(StockTransactions::class)->reverse($this->actor, $this->clinic, $this->branch, $id, 'Test correction');
    }

    // Some upstream migrations support SQLite only. Only the two ledger tables use production DDL.
    private function parents(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE clinics(id bigint PRIMARY KEY,status text);
            CREATE TABLE clinic_branches(id bigint PRIMARY KEY,clinic_id bigint,currency_code text,status text,time_zone text,UNIQUE(clinic_id,id));
            CREATE TABLE users(id bigint PRIMARY KEY,is_active boolean,scope text);
            CREATE TABLE currencies(code text PRIMARY KEY,minor_units integer,is_active boolean);
            CREATE TABLE user_branch_memberships(id bigint,user_id bigint,branch_id bigint,clinic_id bigint,starts_at timestamp,ends_at timestamp,status text);
            CREATE TABLE user_branch_roles(membership_id bigint,role_id bigint);
            CREATE TABLE roles(id bigint,clinic_id bigint,scope text);
            CREATE TABLE role_permissions(role_id bigint,permission_id bigint);
            CREATE TABLE permissions(id bigint,code text,deleted_at timestamp);
            INSERT INTO clinics VALUES(1,'active');
            INSERT INTO clinic_branches VALUES(1,1,'AFN','active','UTC');
            INSERT INTO users VALUES(1,true,'clinic');
            INSERT INTO currencies VALUES('AFN',2,true);
            INSERT INTO user_branch_memberships VALUES(1,1,1,1,'2020-01-01',null,'active');
            INSERT INTO user_branch_roles VALUES(1,1);
            INSERT INTO roles VALUES(1,1,'clinic');
            INSERT INTO permissions(id,code) VALUES(1,'clinic.stock_transactions.view'),(2,'clinic.stock_transactions.post'),
                (3,'clinic.stock_transactions.reverse'),(4,'clinic.stock_transaction_lines.view'),(5,'clinic.stock_transaction_lines.create'),
                (6,'clinic.stock_transaction_lines.update'),(7,'clinic.inventory_lots.view');
            INSERT INTO role_permissions SELECT 1,id FROM permissions;
            CREATE TABLE inventory_items(id bigint PRIMARY KEY,clinic_id bigint,base_unit_code text,lot_tracking boolean,expiry_tracking boolean,is_active boolean,deleted_at timestamp,UNIQUE(clinic_id,id));
            CREATE TABLE measurement_units(code text,"precision" int,deleted_at timestamp);
            CREATE TABLE stock_locations(id bigint PRIMARY KEY,clinic_id bigint,branch_id bigint,status text,deleted_at timestamp,UNIQUE(clinic_id,id));
            CREATE TABLE inventory_lots(id bigint PRIMARY KEY,clinic_id bigint,item_id bigint,lot_code text,received_on date,expiry_date date,deleted_at timestamp,UNIQUE(clinic_id,id));
            CREATE TABLE inventory_lot_locations(clinic_id bigint,lot_id bigint,stock_location_id bigint);
            INSERT INTO inventory_items VALUES (1,1,'pcs',false,false,true,null),(2,1,'pcs',true,false,true,null);
            INSERT INTO measurement_units VALUES ('pcs',0,null);
            INSERT INTO stock_locations VALUES(1,1,1,'active',null);
            INSERT INTO inventory_lots VALUES(1,1,2,'A',null,null,null);
            INSERT INTO inventory_lot_locations VALUES(1,1,1);
            CREATE TABLE goods_receipts(id bigint,clinic_id bigint,branch_id bigint,status text,UNIQUE(clinic_id,id));
            CREATE TABLE stock_transfers(id bigint,clinic_id bigint,UNIQUE(clinic_id,id));
            CREATE TABLE treatment_material_usages(id bigint,clinic_id bigint,session_id bigint,item_id bigint,lot_id bigint,stock_location_id bigint,quantity_base numeric,unit_cost_snapshot numeric,status text,UNIQUE(clinic_id,id));
            CREATE TABLE treatment_sessions(id bigint,clinic_id bigint,branch_id bigint);
            CREATE TABLE goods_receipt_items(clinic_id bigint,goods_receipt_id bigint,item_id bigint,stock_location_id bigint,lot_id bigint,quantity_base numeric,unit_cost_snapshot numeric);
            CREATE TABLE audit_logs(id text PRIMARY KEY,occurred_at text,actor_id bigint,action text,entity_type text,entity_id text,clinic_id bigint,result text,source text,scope text,integrity_hash text);
            CREATE TABLE audit_log_changes(audit_log_id text,field text,old_value text,new_value text,integrity_hash text);
            SQL);
    }
}
