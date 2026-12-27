<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table 141: payments of an expense, in parts or in full. Rows are never deleted. The guard on
 * expenses is widened so that its status may follow what the posted payments add up to.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        $checks = $sqlite ? "CHECK (typeof(amount) IN ('integer','real') AND round(amount,4) = amount)," : '';
        DB::statement(<<<SQL
            CREATE TABLE expense_payments (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                expense_id BIGINT NOT NULL,
                financial_account_id BIGINT NOT NULL,
                amount NUMERIC(19,4) NOT NULL CHECK (amount > 0 AND amount < 1000000000000000),
                currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                status VARCHAR(40) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','posted','reversed')),
                paid_at TIMESTAMPTZ NOT NULL,
                journal_entry_id BIGINT NULL,
                idempotency_key VARCHAR(80) NOT NULL CHECK (length(trim(idempotency_key)) > 0 AND length(idempotency_key) <= 80),
                {$checks}
                UNIQUE (clinic_id, id),
                UNIQUE (clinic_id, idempotency_key),
                FOREIGN KEY (clinic_id, expense_id) REFERENCES expenses (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, financial_account_id) REFERENCES financial_accounts (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, journal_entry_id) REFERENCES journal_entries (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX expense_payments_expense_idx ON expense_payments (clinic_id, expense_id, status)');
        DB::statement('CREATE INDEX expense_payments_lookup_idx ON expense_payments (clinic_id, financial_account_id, currency_code, journal_entry_id)');

        // PostgreSQL gets the constraints above only. Its expense guard still refuses paid statuses,
        // so posting is refused there until the guards are written.
        if (! $sqlite) {
            return;
        }

        $account = 'NOT EXISTS (SELECT 1 FROM expenses e
            JOIN clinic_branches b ON b.clinic_id = e.clinic_id AND b.id = e.branch_id
            JOIN financial_accounts a ON a.clinic_id = e.clinic_id AND a.legal_entity_id = b.legal_entity_id
                AND (a.branch_id IS NULL OR a.branch_id = e.branch_id)
            WHERE e.clinic_id = NEW.clinic_id AND e.id = NEW.expense_id AND e.currency_code = NEW.currency_code
                AND a.id = NEW.financial_account_id AND a.currency_code = NEW.currency_code)';
        // The expense can still take this much: it is approved and not yet covered.
        $room = "NOT EXISTS (SELECT 1 FROM expenses e WHERE e.clinic_id = NEW.clinic_id AND e.id = NEW.expense_id
            AND e.status IN ('approved','partly_paid') AND e.deleted_at IS NULL
            AND round(NEW.amount + (SELECT COALESCE(SUM(x.amount), 0) FROM expense_payments x
                WHERE x.clinic_id = e.clinic_id AND x.expense_id = e.id AND x.status = 'posted'), 4) <= e.amount)";
        foreach ([
            'retain' => ['DELETE', '1'],
            // INSERT OR REPLACE would otherwise remove a row without firing the delete guard.
            'replace' => ['INSERT', 'EXISTS (SELECT 1 FROM expense_payments WHERE id = NEW.id
                OR (clinic_id = NEW.clinic_id AND idempotency_key = NEW.idempotency_key))'],
            'start' => ['INSERT', "NEW.status <> 'pending' OR NEW.journal_entry_id IS NOT NULL OR {$room}"],
            'account_new' => ['INSERT', $account],
            'account_edit' => ['UPDATE', "NEW.status <> 'reversed' AND {$account}"],
            'identity' => ['UPDATE', 'OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.expense_id IS NOT NEW.expense_id
                OR OLD.currency_code IS NOT NEW.currency_code OR OLD.idempotency_key IS NOT NEW.idempotency_key'],
            'final' => ['UPDATE', "OLD.status = 'reversed'"],
            'moves' => ['UPDATE', "OLD.status = 'posted' AND NEW.status <> 'reversed'"],
            // Table 143 may fill in the journal entry once, later.
            'frozen' => ['UPDATE', "(OLD.status <> 'pending' AND (OLD.financial_account_id IS NOT NEW.financial_account_id
                OR OLD.paid_at IS NOT NEW.paid_at OR OLD.amount IS NOT NEW.amount))
                OR (OLD.journal_entry_id IS NOT NULL AND OLD.journal_entry_id IS NOT NEW.journal_entry_id)"],
            'post' => ['UPDATE', "OLD.status = 'pending' AND NEW.status <> 'reversed' AND {$room}"],
        ] as $name => [$event, $condition]) {
            DB::unprepared("CREATE TRIGGER expense_payments_{$name} BEFORE {$event} ON expense_payments WHEN {$condition}
                BEGIN SELECT RAISE(ABORT, 'expense_payments_{$name}'); END");
        }

        DB::unprepared("CREATE TRIGGER expense_payments_hold BEFORE UPDATE ON expenses
            WHEN NEW.status = 'void' AND OLD.status <> 'void' AND EXISTS (SELECT 1 FROM expense_payments x
                WHERE x.clinic_id = OLD.clinic_id AND x.expense_id = OLD.id AND x.status <> 'reversed')
            BEGIN SELECT RAISE(ABORT, 'expense_payments_hold'); END");

        $paid = "(SELECT round(COALESCE(SUM(x.amount), 0), 4) FROM expense_payments x
            WHERE x.clinic_id = OLD.clinic_id AND x.expense_id = OLD.id AND x.status = 'posted')";
        $this->expensesGuard("AND NOT (OLD.status IN ('approved','partly_paid','paid') AND OLD.deleted_at IS NULL AND NEW.deleted_at IS NULL
            AND NEW.status = CASE WHEN {$paid} = 0 THEN 'approved' WHEN {$paid} < OLD.amount THEN 'partly_paid'
                WHEN {$paid} = OLD.amount THEN 'paid' END)");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS expense_payments_hold');
            $this->expensesGuard('');
        }
        Schema::dropIfExists('expense_payments');
    }

    /**
     * Table 139's guard, with room for the status moves that payments make.
     *
     * @param  literal-string  $settle
     */
    private function expensesGuard(string $settle): void
    {
        $invalid = "NEW.id <> OLD.id OR NEW.clinic_id <> OLD.clinic_id OR NEW.created_by <> OLD.created_by
            OR NEW.created_at <> OLD.created_at OR NEW.expense_no <> OLD.expense_no
            OR (NEW.journal_entry_id IS DISTINCT FROM OLD.journal_entry_id AND
                (OLD.journal_entry_id IS NOT NULL OR OLD.status <> 'approved' OR NEW.status <> 'approved'))
            OR (NEW.status <> OLD.status AND NOT (
                OLD.deleted_at IS NULL AND NEW.deleted_at IS NULL AND OLD.journal_entry_id IS NULL AND
                ((OLD.status = 'recorded' AND NEW.status IN ('approved','rejected','void'))
                OR (OLD.status = 'approved' AND NEW.status = 'void'))) {$settle})
            OR (NEW.approved_by IS DISTINCT FROM OLD.approved_by AND NOT (OLD.status = 'recorded' AND NEW.status = 'approved'))";
        foreach (['branch_id', 'category_id', 'supplier_id', 'expense_date', 'currency_code', 'amount', 'description', 'title', 'account_id'] as $field) {
            $invalid .= " OR ((OLD.status <> 'recorded' OR NEW.status <> 'recorded' OR OLD.deleted_at IS NOT NULL
                OR NEW.deleted_at IS NOT NULL OR OLD.journal_entry_id IS NOT NULL) AND NEW.{$field} IS DISTINCT FROM OLD.{$field})";
        }
        DB::statement('DROP TRIGGER IF EXISTS expenses_guard');
        DB::unprepared("CREATE TRIGGER expenses_guard BEFORE UPDATE ON expenses WHEN {$invalid}
            BEGIN SELECT RAISE(ABORT, 'Invalid expense change'); END");
    }
};
