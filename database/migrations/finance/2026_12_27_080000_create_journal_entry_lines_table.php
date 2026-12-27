<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table 143: journal lines. A line has a debit or a credit, and changes only while its entry is a draft.
 * This replaces the journal_entries_unposted trigger of table 137 with the balance rule.
 * The branch of a line is checked against the legal entity in the service only: a trigger that reads
 * clinic_branches would break later rebuilds of that table.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        // SQLite would otherwise keep text in a numeric column.
        $numbers = $sqlite ? "CHECK (typeof(debit) IN ('integer','real') AND typeof(credit) IN ('integer','real'))," : '';
        DB::statement(<<<SQL
            CREATE TABLE journal_entry_lines (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                journal_entry_id BIGINT NOT NULL,
                account_id BIGINT NOT NULL,
                financial_account_id BIGINT NULL,
                branch_id BIGINT NULL,
                debit NUMERIC(19,4) NOT NULL,
                credit NUMERIC(19,4) NOT NULL,
                description TEXT NULL CHECK (description IS NULL OR length(description) <= 1000),
                {$numbers}
                CHECK (debit >= 0 AND credit >= 0 AND (debit = 0) <> (credit = 0)),
                CHECK (debit < 100000000000 AND credit < 100000000000),
                FOREIGN KEY (clinic_id, journal_entry_id) REFERENCES journal_entries (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, account_id) REFERENCES chart_of_accounts (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, financial_account_id) REFERENCES financial_accounts (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX journal_entry_lines_entry_idx ON journal_entry_lines (clinic_id, journal_entry_id)');
        foreach (['account_id', 'financial_account_id', 'branch_id'] as $column) {
            DB::statement("CREATE INDEX journal_entry_lines_{$column}_idx ON journal_entry_lines (clinic_id, {$column})");
        }

        // PostgreSQL gets the constraints above only; its guards and the deferred balance trigger are not written yet.
        if (! $sqlite) {
            return;
        }

        $unfit = 'EXISTS (SELECT 1 FROM journal_entries e WHERE e.clinic_id = NEW.clinic_id AND e.id = NEW.journal_entry_id
            AND '.$this->misfit('NEW', 'e').')';

        foreach ([
            // INSERT OR REPLACE would otherwise remove a line without firing the delete guard.
            'replace' => ['INSERT', 'EXISTS (SELECT 1 FROM journal_entry_lines WHERE id = NEW.id)'],
            'draft_new' => ['INSERT', 'NOT '.$this->draft('NEW')],
            'draft_edit' => ['UPDATE', 'NOT '.$this->draft('OLD')],
            'draft_remove' => ['DELETE', 'NOT '.$this->draft('OLD')],
            'identity' => ['UPDATE', 'OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.journal_entry_id IS NOT NEW.journal_entry_id'],
            'fit_new' => ['INSERT', $unfit],
            'fit_edit' => ['UPDATE', $unfit],
        ] as $name => [$event, $condition]) {
            DB::unprepared("CREATE TRIGGER journal_entry_lines_{$name} BEFORE {$event} ON journal_entry_lines WHEN {$condition}
                BEGIN SELECT RAISE(ABORT, 'journal_entry_lines_{$name}'); END");
        }

        $lines = 'FROM journal_entry_lines l WHERE l.clinic_id = NEW.clinic_id AND l.journal_entry_id = NEW.id';
        // Totals are compared as whole ten-thousandths so that binary fractions cannot unbalance an entry.
        DB::unprepared("CREATE TRIGGER journal_entries_balance BEFORE UPDATE ON journal_entries
            WHEN OLD.status <> 'posted' AND NEW.status = 'posted' AND (
                (SELECT COUNT(*) {$lines}) < 2
                OR (SELECT SUM(CAST(round(l.debit * 10000) AS INTEGER)) - SUM(CAST(round(l.credit * 10000) AS INTEGER)) {$lines}) <> 0
                OR EXISTS (SELECT 1 {$lines} AND {$this->misfit('l', 'NEW')}))
            BEGIN SELECT RAISE(ABORT, 'journal_entries_balance'); END");
        DB::unprepared("CREATE TRIGGER journal_entries_reversal BEFORE UPDATE ON journal_entries
            WHEN OLD.status = 'posted' AND NEW.status = 'reversed' AND NOT EXISTS (SELECT 1 FROM journal_entries r
                WHERE r.clinic_id = NEW.clinic_id AND r.reversal_of_id = NEW.id AND r.status = 'posted')
            BEGIN SELECT RAISE(ABORT, 'journal_entries_reversal'); END");
        DB::unprepared('DROP TRIGGER journal_entries_unposted');
    }

    /**
     * @param  'NEW'|'OLD'  $row
     * @return literal-string
     */
    private function draft(string $row): string
    {
        return "EXISTS (SELECT 1 FROM journal_entries e WHERE e.clinic_id = {$row}.clinic_id
            AND e.id = {$row}.journal_entry_id AND e.status = 'draft')";
    }

    /**
     * What makes a line unfit for its entry: the branch, the currency precision or the financial account.
     *
     * @param  literal-string  $line
     * @param  literal-string  $entry
     * @return literal-string
     */
    private function misfit(string $line, string $entry): string
    {
        return "(({$entry}.branch_id IS NOT NULL AND {$line}.branch_id IS NOT {$entry}.branch_id)
            OR EXISTS (SELECT 1 FROM currencies c WHERE c.code = {$entry}.currency_code
                AND (round({$line}.debit, c.minor_units) <> {$line}.debit OR round({$line}.credit, c.minor_units) <> {$line}.credit))
            OR ({$line}.financial_account_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM financial_accounts f
                WHERE f.clinic_id = {$line}.clinic_id AND f.id = {$line}.financial_account_id AND f.legal_entity_id = {$entry}.legal_entity_id
                AND f.currency_code = {$entry}.currency_code AND (f.branch_id IS NULL OR f.branch_id IS {$line}.branch_id))))";
    }

    public function down(): void
    {
        if (DB::table('journal_entry_lines')->exists()) {
            throw new RuntimeException('Cannot drop retained journal lines.');
        }
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared('DROP TRIGGER journal_entries_balance');
            DB::unprepared('DROP TRIGGER journal_entries_reversal');
            DB::unprepared("CREATE TRIGGER journal_entries_unposted BEFORE UPDATE ON journal_entries
                WHEN OLD.status <> 'posted' AND NEW.status = 'posted'
                BEGIN SELECT RAISE(ABORT, 'journal_entries_unposted'); END");
        }
        Schema::drop('journal_entry_lines');
    }
};
