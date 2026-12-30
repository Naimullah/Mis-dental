<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\TestCase;

final class JournalEntryLinePostgresTest extends TestCase
{
    /** Run only on an owner-approved, freshly initialized loopback cluster. */
    public function test_postgres_journal_integrity_and_deferred_balance(): void
    {
        $path = getenv('JOURNAL143_PG_DIR');
        $port = (int) getenv('JOURNAL143_PG_PORT');
        $password = getenv('JOURNAL143_PG_PASSWORD');
        if (! $path || ! $port || ! $password) {
            $this->markTestSkipped('Requires an approved disposable PostgreSQL cluster for journal lines.');
        }
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertNotFalse(realpath($path));
        $original = DB::getDefaultConnection();
        $schema = 'journal143_'.bin2hex(random_bytes(6));
        $connection = [
            'driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => $port, 'database' => 'postgres',
            'username' => 'journal143_test', 'password' => $password, 'charset' => 'utf8',
            'prefix' => '', 'search_path' => $schema,
        ];
        config(['database.connections.journal143' => $connection, 'database.connections.writer143' => $connection]);
        DB::setDefaultConnection('journal143');
        $created = false;
        try {
            $this->assertSame(realpath($path), realpath(DB::scalar('SHOW data_directory')));
            $this->assertSame('journal143_test', DB::scalar('SELECT current_user'));
            DB::statement("CREATE SCHEMA $schema");
            $created = true;
            $this->assertSame($schema, DB::scalar('SELECT current_schema()'));
            $this->parents();
            $guards = require database_path('migrations/finance/2026_12_29_110000_guard_postgres_journal_entries_and_lines.php');
            $guards->up();
            $guards->down();
            $guards->up();
            $this->assertTrue(DB::scalar("SELECT tgdeferrable AND tginitdeferred FROM pg_trigger
                WHERE tgrelid = 'journal_entries'::regclass AND tgname = 'journal_entries_balance'"));
            $this->assertSame(4, DB::scalar("SELECT count(*) FROM pg_constraint WHERE conrelid = 'journal_entry_lines'::regclass
                AND contype = 'f' AND cardinality(conkey) = 2 AND convalidated"));

            $this->checkPosting();
            $this->checkReversal();
            $this->checkVoidedDraft();
            $this->checkConcurrentWriter();
        } finally {
            DB::purge('writer143');
            if ($created) {
                if (DB::transactionLevel()) {
                    DB::rollBack();
                }
                DB::statement("DROP SCHEMA $schema CASCADE");
            }
            DB::purge('journal143');
            DB::setDefaultConnection($original);
        }
    }

    private function parents(): void
    {
        // Only prerequisite shapes are synthetic. Financial accounts still have a SQLite-only migration.
        DB::unprepared(<<<'SQL'
            CREATE TABLE clinics (id bigint PRIMARY KEY);
            CREATE TABLE users (id bigint PRIMARY KEY);
            CREATE TABLE currencies (code char(3) PRIMARY KEY, minor_units integer NOT NULL);
            CREATE TABLE clinic_legal_entities (clinic_id bigint, id bigint, PRIMARY KEY (clinic_id, id));
            CREATE TABLE clinic_branches (clinic_id bigint, id bigint, legal_entity_id bigint, PRIMARY KEY (clinic_id, id));
            CREATE TABLE financial_accounts (clinic_id bigint, id bigint, legal_entity_id bigint, branch_id bigint,
                currency_code char(3), is_active boolean DEFAULT true, deleted_at timestamp, PRIMARY KEY (clinic_id, id));
            INSERT INTO clinics VALUES (1), (2);
            INSERT INTO users VALUES (1), (2);
            INSERT INTO currencies VALUES ('AFN',2), ('JPY',0), ('KWD',3), ('XTS',4);
            INSERT INTO clinic_legal_entities VALUES (1,10), (1,11), (2,20);
            INSERT INTO clinic_branches VALUES (1,101,10), (1,102,10), (1,103,11), (2,201,20);
            INSERT INTO financial_accounts (clinic_id,id,legal_entity_id,branch_id,currency_code)
                VALUES (1,11,10,101,'AFN'), (1,12,10,102,'AFN'), (1,13,10,NULL,'JPY'), (2,21,20,201,'AFN');
            SQL);
        foreach ([
            '2026_12_23_180000_create_chart_of_accounts_table',
            '2026_12_23_190000_create_accounting_periods_table',
            '2026_12_26_230000_create_journal_entries_table',
            '2026_12_27_080000_create_journal_entry_lines_table',
        ] as $migration) {
            (require database_path("migrations/finance/$migration.php"))->up();
        }
        DB::unprepared(<<<'SQL'
            INSERT INTO chart_of_accounts (clinic_id,code,name,account_class,normal_balance)
                VALUES (1,'100','Cash','asset','debit'), (1,'200','Capital','equity','credit'), (2,'100','Cash','asset','debit');
            INSERT INTO accounting_periods (clinic_id,legal_entity_id,starts_on,ends_on) VALUES (1,10,'2026-01-01','2026-12-31');
            SQL);
    }

    /** @param array<string,mixed> $values */
    private function draft(string $number, array $values = []): int
    {
        return DB::table('journal_entries')->insertGetId($values + [
            'clinic_id' => 1, 'legal_entity_id' => 10, 'branch_id' => 101, 'journal_no' => $number,
            'accounting_date' => '2026-01-02', 'currency_code' => 'AFN', 'source_module' => 'manual',
            'source_event_key' => $number, 'created_by' => 1, 'created_at' => now(),
        ]);
    }

    /** @param array<string,mixed> $values */
    private function line(int $entry, string $debit, string $credit, array $values = []): int
    {
        return DB::table('journal_entry_lines')->insertGetId($values + [
            'clinic_id' => 1, 'journal_entry_id' => $entry, 'branch_id' => 101,
            'account_id' => $debit === '0' ? 2 : 1, 'debit' => $debit, 'credit' => $credit,
        ]);
    }

    private function postEntry(int $id): void
    {
        $this->assertSame(1, DB::table('journal_entries')->where('id', $id)->update([
            'status' => 'posted', 'posted_by' => 2, 'posted_at' => now(),
        ]));
    }

    private function checkPosting(): void
    {
        $this->reject(fn () => $this->draft('BAD', ['status' => 'posted', 'posted_by' => 1, 'posted_at' => now()]));
        $entry = $this->draft('J1');
        $this->reject(fn () => $this->postEntry($entry));
        $this->reject(fn () => $this->line($entry, '1', '2'));
        $this->reject(fn () => $this->line($entry, '0', '0'));
        $this->reject(fn () => $this->line($entry, '-1', '0'));
        $this->reject(fn () => $this->line($entry, '1.001', '0'));
        foreach (['account_id' => 3, 'branch_id' => 201, 'financial_account_id' => 21, 'clinic_id' => 2] as $key => $value) {
            $this->reject(fn () => $this->line($entry, '1', '0', [$key => $value]));
        }
        foreach ([12, 13] as $invalid) {
            $this->reject(fn () => $this->line($entry, '1', '0', ['financial_account_id' => $invalid]));
        }
        $foreign = $this->draft('FOREIGN', ['clinic_id' => 2, 'branch_id' => 201, 'legal_entity_id' => 20]);
        $this->reject(fn () => $this->line($foreign, '1', '0'));
        $this->reject(fn () => $this->line($entry, '1', '0', ['branch_id' => null]));
        $three = $this->draft('J3', ['currency_code' => 'KWD']);
        $this->reject(fn () => $this->line($three, '1.2345', '0'));
        $this->line($three, '1.234', '0');
        $this->line($three, '0', '1.234');
        $this->postEntry($three);
        $high = $this->draft('J4', ['currency_code' => 'XTS']);
        $precise = $this->line($high, '99999999999.9999', '0');
        $this->assertSame('99999999999.9999', DB::table('journal_entry_lines')->where('id', $precise)->value('debit'));
        $this->reject(fn () => DB::table('journal_entries')->where('id', $high)->update(['currency_code' => 'JPY']));
        $this->assertSame(1, DB::table('journal_entry_lines')->where('id', $precise)->delete());

        $id = $this->line($entry, '0.10', '0', ['financial_account_id' => 11]);
        $this->reject(fn () => $this->postEntry($entry));
        $this->reject(fn () => DB::table('journal_entry_lines')->where('id', $id)->update(['journal_entry_id' => $high]));
        $this->line($entry, '0.20', '0');
        $credit = $this->line($entry, '0', '0.31');
        // A successful UPDATE followed by a failed COMMIT proves the trigger was deferred.
        $pdo = DB::connection()->getPdo();
        $pdo->beginTransaction();
        $this->postEntry($entry);
        $this->assertSame('posted', DB::table('journal_entries')->where('id', $entry)->value('status'));
        $this->reject(fn () => $pdo->commit());
        $this->assertSame('draft', DB::table('journal_entries')->where('id', $entry)->value('status'));
        DB::table('journal_entry_lines')->where('id', $credit)->update(['credit' => '0.30']);
        DB::table('accounting_periods')->update(['status' => 'closing']);
        $this->reject(fn () => $this->postEntry($entry));
        DB::table('accounting_periods')->update(['status' => 'open']);
        DB::table('chart_of_accounts')->where('id', 1)->update(['is_active' => false]);
        $this->reject(fn () => $this->postEntry($entry));
        DB::table('chart_of_accounts')->where('id', 1)->update(['is_active' => true]);
        $this->postEntry($entry);
        $this->reject(fn () => $this->line($entry, '1', '0'));
        $this->reject(fn () => DB::table('journal_entry_lines')->where('id', $id)->update(['debit' => '50']));
        $this->reject(fn () => DB::table('journal_entry_lines')->where('id', $id)->delete());
        $this->reject(fn () => DB::table('journal_entries')->where('id', $entry)->delete());
        $this->reject(fn () => DB::table('journal_entries')->where('id', $entry)->update(['status' => 'draft']));
        $this->reject(fn () => DB::table('journal_entries')->where('id', $entry)->update(['status' => 'reversed']));
    }

    private function checkReversal(): void
    {
        $original = DB::table('journal_entries')->where('journal_no', 'J1')->value('id');
        $mirror = $this->draft('R1', ['reversal_of_id' => $original]);
        $this->line($mirror, '0', '0.10', ['account_id' => 1, 'financial_account_id' => 11]);
        $this->line($mirror, '0', '0.20', ['account_id' => 1]);
        $id = $this->line($mirror, '0.30', '0', ['account_id' => 1]);
        $reverse = function () use ($original, $mirror): void {
            $this->postEntry($mirror);
            DB::table('journal_entries')->where('id', $original)->update(['status' => 'reversed']);
        };
        $pdo = DB::connection()->getPdo();
        $pdo->beginTransaction();
        $reverse();
        $this->reject(fn () => $pdo->commit());
        DB::table('journal_entry_lines')->where('id', $id)->update(['account_id' => 2]);
        DB::transaction($reverse);
        $this->assertSame('reversed', DB::table('journal_entries')->where('id', $original)->value('status'));
        $this->reject(fn () => DB::table('journal_entry_lines')->where('journal_entry_id', $original)->delete());
        $this->reject(fn () => DB::table('journal_entries')->where('id', $original)->update(['description' => 'rewrite']));
    }

    private function checkVoidedDraft(): void
    {
        $entry = $this->draft('VOID', ['branch_id' => null]);
        $this->reject(fn () => $this->line($entry, '1', '0', ['branch_id' => 103]));
        $this->line($entry, '1', '0', ['branch_id' => null]);
        DB::table('journal_entries')->where('id', $entry)->update(['status' => 'reversed']);
        $this->reject(fn () => DB::table('journal_entry_lines')->where('journal_entry_id', $entry)->delete());
        $this->reject(fn () => $this->postEntry($entry));
    }

    private function checkConcurrentWriter(): void
    {
        $entry = $this->draft('RACE');
        $this->line($entry, '1', '0');
        $this->line($entry, '0', '1');
        $writer = DB::connection('writer143');
        $this->assertSame(DB::scalar('SHOW data_directory'), $writer->scalar('SHOW data_directory'));
        $writer->statement("SET lock_timeout = '500ms'");
        $add = fn () => $writer->table('journal_entry_lines')->insert([
            'clinic_id' => 1, 'journal_entry_id' => $entry, 'account_id' => 1,
            'branch_id' => 101, 'debit' => 3, 'credit' => 0,
        ]);
        DB::beginTransaction();
        $this->postEntry($entry);
        $this->reject($add, '55P03');
        DB::commit();
        $this->reject($add);
        $this->assertSame(2, DB::table('journal_entry_lines')->where('journal_entry_id', $entry)->count());
    }

    private function reject(callable $operation, string $state = '23514'): void
    {
        try {
            $operation();
            $this->fail('Invalid journal operation succeeded.');
        } catch (PDOException $error) {
            $this->assertSame($state, $error->getCode(), $error->getMessage());
        }
    }
}
