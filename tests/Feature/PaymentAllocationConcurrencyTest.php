<?php

namespace Tests\Feature;

use App\Models\Branches\ClinicBranch;
use App\Models\Users\User;
use App\Services\Finance\PaymentAllocationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class PaymentAllocationConcurrencyTest extends TestCase
{
    public static function races(): array
    {
        return ['same payment' => [1, 2], 'same invoice' => [2, 1]];
    }

    #[DataProvider('races')]
    public function test_competing_allocations_cannot_exceed_either_limit(int $payment, int $invoice): void
    {
        if (! getenv('ALLOCATION_PG_TEST_URL') || ! getenv('ALLOCATION_PG_APPROVED_DATABASE')) {
            $this->markTestSkipped('Requires explicit approval of a disposable PostgreSQL database for 087.');
        }
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $original = DB::getDefaultConnection();
        $schema = 'allocation_test_'.bin2hex(random_bytes(10));
        self::connect($schema);
        DB::statement("CREATE SCHEMA $schema");
        $worker = null;
        try {
            $this->assertSame($schema, DB::scalar('SELECT current_schema()'));
            $this->parents();
            (require database_path('migrations/finance/2026_12_21_160000_create_payment_allocations_table.php'))->up();

            // Keep the first service write uncommitted until the competing process is actually waiting on us.
            DB::beginTransaction();
            self::allocate(1, 1);
            $worker = new Process([PHP_BINARY], base_path(), [
                'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => '',
                'ALLOCATION_SCHEMA' => $schema, 'ALLOCATION_PAYMENT' => (string) $payment, 'ALLOCATION_INVOICE' => (string) $invoice,
            ], <<<'PHP'
                <?php
                require 'vendor/autoload.php';
                $app = require 'bootstrap/app.php';
                $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                Tests\Feature\PaymentAllocationConcurrencyTest::compete();
                PHP);
            $worker->start();
            $blocked = false;
            $deadline = microtime(true) + 15;
            while ($worker->isRunning() && microtime(true) < $deadline) {
                DB::select('SELECT pg_stat_clear_snapshot()');
                if (DB::scalar('SELECT count(*) FROM pg_stat_activity WHERE application_name = ? AND pg_backend_pid() = ANY(pg_blocking_pids(pid))', [$schema])) {
                    $blocked = true;
                    break;
                }
                usleep(30000);
            }
            $this->assertTrue($blocked, 'A competing service write did not wait for the first transaction.');
            DB::commit();
            $this->assertSame(0, $worker->wait(), 'The second write must fail specifically on the balance limit.');
            $this->assertSame(1, DB::table('payment_allocations')->count());
            $this->assertSame('7.0000', DB::table('payment_allocations')->value('applied_amount'));
            $this->assertSame(1, DB::table('invoice_events')->count());
            $this->assertSame(1, DB::table('audit_logs')->count());
        } finally {
            $worker?->stop();
            if (DB::transactionLevel() > 0) {
                DB::rollBack(0);
            }
            DB::statement("DROP SCHEMA $schema CASCADE");
            DB::setDefaultConnection($original);
            DB::purge('allocation_test');
        }
    }

    private static function connect(string $schema): void
    {
        $url = getenv('ALLOCATION_PG_TEST_URL');
        $name = getenv('ALLOCATION_PG_APPROVED_DATABASE');
        if (! app()->environment('testing') || app()->configurationIsCached()
            || ! preg_match('/^allocation_test_[a-f0-9]{20}$/D', $schema)
            || ! $name || ! $url || ! in_array(parse_url($url, PHP_URL_SCHEME), ['postgres', 'postgresql', 'pgsql'], true)
            || ! parse_url($url, PHP_URL_HOST) || parse_url($url, PHP_URL_PATH) !== '/'.$name) {
            throw new \RuntimeException('Expected an explicitly approved disposable PostgreSQL URL and matching database name.');
        }
        config(['database.connections.allocation_test' => [
            'driver' => 'pgsql', 'url' => $url, 'search_path' => $schema, 'charset' => 'utf8', 'prefix' => '',
        ]]);
        DB::setDefaultConnection('allocation_test');
        if (DB::getDriverName() !== 'pgsql' || DB::scalar('SELECT current_database()') !== $name) {
            throw new \RuntimeException('Unexpected PostgreSQL test database.');
        }
        DB::statement("SET search_path TO $schema");
        DB::statement("SET TIME ZONE 'UTC'");
        DB::statement("SET lock_timeout TO '20s'");
    }

    public static function compete(): void
    {
        $schema = getenv('ALLOCATION_SCHEMA');
        self::connect($schema);
        if (DB::scalar('SELECT current_schema()') !== $schema) {
            exit(2);
        }
        DB::statement("SET application_name TO '$schema'");
        try {
            self::allocate((int) getenv('ALLOCATION_PAYMENT'), (int) getenv('ALLOCATION_INVOICE'));
        } catch (ValidationException $exception) {
            if ($exception->errors() === ['applied_amount' => [__('Amount exceeds the available payment or invoice balance.')]]) {
                return;
            }
        }
        exit(3);
    }

    private static function allocate(int $payment, int $invoice): void
    {
        $actor = (new User)->forceFill(['id' => 1, 'scope' => 'clinic']);
        app(PaymentAllocationService::class)->apply($actor, ClinicBranch::findOrFail(1), [
            'payment_id' => $payment, 'invoice_id' => $invoice, 'applied_amount' => '7',
        ]);
    }

    // Only the dependencies used by the real policy, service, allocation migration and signed audit.
    private function parents(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE clinics (id bigint PRIMARY KEY, status text);
            INSERT INTO clinics VALUES (1,'active');
            CREATE TABLE currencies (code char(3) PRIMARY KEY, minor_units smallint NOT NULL);
            INSERT INTO currencies VALUES ('AFN',2);
            CREATE TABLE clinic_branches (id bigint PRIMARY KEY, clinic_id bigint, status text);
            INSERT INTO clinic_branches VALUES (1,1,'active');
            CREATE TABLE users (id bigint PRIMARY KEY, is_active boolean, scope text);
            INSERT INTO users VALUES (1,true,'clinic');
            CREATE TABLE user_branch_memberships (id bigint, user_id bigint, branch_id bigint, clinic_id bigint,
                status text, starts_at timestamptz, ends_at timestamptz);
            INSERT INTO user_branch_memberships VALUES (1,1,1,1,'active','2020-01-01',NULL);
            CREATE TABLE roles (id bigint, scope text, clinic_id bigint);
            INSERT INTO roles VALUES (1,'clinic',1);
            CREATE TABLE user_branch_roles (membership_id bigint, role_id bigint);
            INSERT INTO user_branch_roles VALUES (1,1);
            CREATE TABLE permissions (id bigint, code text, deleted_at timestamptz);
            INSERT INTO permissions VALUES (1,'clinic.payment_allocations.view',NULL),(2,'clinic.payment_allocations.create',NULL);
            CREATE TABLE role_permissions (role_id bigint, permission_id bigint);
            INSERT INTO role_permissions VALUES (1,1),(1,2);
            CREATE TABLE patient_payments (id bigint PRIMARY KEY, clinic_id bigint NOT NULL REFERENCES clinics,
                collected_at_branch_id bigint NOT NULL, patient_id bigint NOT NULL, currency_code char(3) NOT NULL REFERENCES currencies,
                amount numeric(19,4) NOT NULL CHECK (amount > 0), status text NOT NULL CHECK (status IN ('pending','posted','reversed')),
                UNIQUE(clinic_id,id));
            INSERT INTO patient_payments VALUES (1,1,1,1,'AFN',10,'posted'),(2,1,1,1,'AFN',10,'posted');
            CREATE TABLE invoices (id bigint PRIMARY KEY, clinic_id bigint NOT NULL REFERENCES clinics, branch_id bigint NOT NULL,
                patient_id bigint NOT NULL, currency_code char(3) NOT NULL REFERENCES currencies, grand_total_snapshot numeric(19,4) NOT NULL,
                status text NOT NULL CHECK (status IN ('draft','issued','partly_paid','paid','void','credited')),
                updated_at timestamptz, UNIQUE(clinic_id,id));
            INSERT INTO invoices VALUES (1,1,1,1,'AFN',10,'issued',now()),(2,1,1,1,'AFN',10,'issued',now());
            CREATE TABLE invoice_events (clinic_id bigint, invoice_id bigint, actor_id bigint, occurred_at timestamptz, from_status text, to_status text);
            CREATE TABLE audit_logs (id char(26) PRIMARY KEY, occurred_at timestamptz, actor_id bigint, action text, entity_type text,
                entity_id text, clinic_id bigint, result text, source text, scope text, integrity_hash char(64));
            CREATE TABLE audit_log_changes (audit_log_id char(26) REFERENCES audit_logs, field text, old_value text, new_value text, integrity_hash char(64));
            SQL);
    }
}
