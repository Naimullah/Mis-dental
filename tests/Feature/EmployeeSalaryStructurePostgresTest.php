<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class EmployeeSalaryStructurePostgresTest extends TestCase
{
    public function test_disposable_postgres_salary_guards_and_concurrent_overlap(): void
    {
        $path = getenv('SALARY107_PG_DIR');
        $port = (int) getenv('SALARY107_PG_PORT');
        $password = getenv('SALARY107_PG_PASSWORD');
        if (! $path || ! $port || ! $password) {
            $this->markTestSkipped('Requires an explicitly approved disposable PostgreSQL cluster for table 107.');
        }
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertNotFalse(realpath($path));
        $this->assertMatchesRegularExpression('/\A[a-zA-Z0-9]{24,}\z/', $password);
        $original = DB::getDefaultConnection();
        $schema = 'salary107_'.bin2hex(random_bytes(6));
        config(['database.connections.salary107' => [
            'driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => $port, 'database' => 'postgres',
            'username' => 'salary107_test', 'password' => $password, 'charset' => 'utf8',
            'prefix' => '', 'search_path' => $schema,
        ]]);
        DB::setDefaultConnection('salary107');
        $created = false;
        $second = null;
        try {
            $this->assertSame(realpath($path), realpath(DB::scalar('SHOW data_directory')));
            $this->assertSame('salary107_test', DB::scalar('SELECT current_user'));
            DB::statement("CREATE SCHEMA $schema");
            $created = true;
            $this->assertSame($schema, DB::scalar('SELECT current_schema()'));
            DB::unprepared(<<<'SQL'
                CREATE TABLE clinics (id BIGINT PRIMARY KEY);
                CREATE TABLE users (id BIGINT PRIMARY KEY);
                CREATE TABLE currencies (code CHAR(3) PRIMARY KEY);
                CREATE TABLE employees (id BIGINT PRIMARY KEY, clinic_id BIGINT NOT NULL REFERENCES clinics(id), UNIQUE(clinic_id,id));
                INSERT INTO clinics VALUES (1),(2);
                INSERT INTO employees VALUES (11,1),(22,2);
                INSERT INTO users VALUES (1);
                INSERT INTO currencies VALUES ('AFN');
                SQL);
            $migration = require database_path('migrations/staff/2026_12_23_110000_create_employee_salary_structures_table.php');
            $migration->up();
            $table = 'employee_salary_structures';
            $base = ['clinic_id' => 1, 'employee_id' => 11, 'base_salary' => '999999999999999.9999',
                'fixed_allowance' => '0.1234', 'currency_code' => 'AFN', 'effective_from' => '2026-01-01', 'effective_to' => '2026-01-31'];
            $id = DB::table($table)->insertGetId($base);
            $this->assertSame($base['base_salary'], DB::table($table)->where('id', $id)->value('base_salary'));
            $this->assertSame('0.1234', DB::table($table)->where('id', $id)->value('fixed_allowance'));
            $next = [...$base, 'effective_from' => '2026-02-01', 'effective_to' => null];
            $this->reject('23503', fn () => DB::table($table)->insert([...$next, 'employee_id' => 22]));
            $this->reject('23503', fn () => DB::table($table)->insert([...$next, 'approved_by' => 99]));
            $this->reject('23514', fn () => DB::table($table)->insert([...$next, 'effective_to' => '2026-01-01']));
            $this->reject('23P01', fn () => DB::table($table)->insert([...$next, 'effective_from' => '2026-01-31']));
            $nextId = DB::table($table)->insertGetId($next);
            $this->reject('23P01', fn () => DB::table($table)->where('id', $id)->update(['effective_to' => '2026-02-01']));
            $this->reject('P0001', fn () => DB::table($table)->where('id', $id)->delete());
            $this->reject('P0001', fn () => DB::table($table)->where('id', $id)->update(['clinic_id' => 2, 'employee_id' => 22]));
            DB::table($table)->where('id', $nextId)->update(['deleted_at' => now()]);
            DB::table($table)->insert($next);
            $this->reject('23P01', fn () => DB::table($table)->where('id', $nextId)->update(['deleted_at' => null]));

            // The second connection must wait on the first insert, then lose the overlap race.
            $second = pg_connect("host=127.0.0.1 port=$port dbname=postgres user=salary107_test password=$password connect_timeout=4", PGSQL_CONNECT_FORCE_NEW);
            $this->assertNotFalse($second);
            $directory = pg_query($second, 'SHOW data_directory');
            $this->assertNotFalse($directory);
            $this->assertSame(realpath($path), realpath((string) pg_fetch_result($directory, 0, 0)));
            pg_query($second, "SET search_path TO $schema");
            pg_query($second, "SET statement_timeout = '10s'");
            DB::beginTransaction();
            DB::table($table)->insert([...$next, 'clinic_id' => 2, 'employee_id' => 22]);
            $this->assertTrue(pg_send_query($second, "INSERT INTO employee_salary_structures
                (clinic_id,employee_id,base_salary,fixed_allowance,currency_code,effective_from)
                VALUES (2,22,10,1,'AFN','2026-04-01')"));
            $deadline = microtime(true) + 4;
            do {
                usleep(25000);
                $blocked = DB::scalar('SELECT pg_backend_pid() = ANY(pg_blocking_pids(?))', [pg_get_pid($second)]);
            } while (! $blocked && microtime(true) < $deadline);
            DB::commit();
            $this->assertTrue((bool) $blocked);
            $result = pg_get_result($second);
            $this->assertNotFalse($result);
            $this->assertSame('23P01', pg_result_error_field($result, PGSQL_DIAG_SQLSTATE));
            $this->assertSame(1, DB::table($table)->where('employee_id', 22)->count());
            $migration->down();
        } finally {
            if ($created && DB::transactionLevel()) {
                DB::rollBack();
            }
            if ($second) {
                pg_close($second);
            }
            if ($created) {
                DB::statement("DROP SCHEMA $schema CASCADE");
            }
            DB::disconnect('salary107');
            DB::setDefaultConnection($original);
        }
    }

    private function reject(string $state, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Invalid salary write succeeded.');
        } catch (QueryException $error) {
            $this->assertSame($state, $error->getCode());
        }
    }
}
