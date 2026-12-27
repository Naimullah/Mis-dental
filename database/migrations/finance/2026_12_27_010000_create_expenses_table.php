<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        $checks = $sqlite ? "CHECK (date(expense_date,'+0 days') IS expense_date),
            CHECK (typeof(amount) IN ('integer','real') AND round(amount,4) = amount)," : '';

        DB::statement(<<<SQL
            CREATE TABLE expenses (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                branch_id BIGINT NOT NULL,
                category_id BIGINT NOT NULL,
                supplier_id BIGINT,
                expense_no VARCHAR(40) NOT NULL CHECK (length(expense_no) BETWEEN 1 AND 40 AND trim(expense_no) = expense_no),
                expense_date DATE NOT NULL,
                currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON DELETE RESTRICT,
                amount NUMERIC(19,4) NOT NULL CHECK (amount > 0 AND amount < 1000000000000000),
                description TEXT,
                status VARCHAR(40) NOT NULL DEFAULT 'recorded'
                    CHECK (status IN ('recorded','approved','partly_paid','paid','rejected','void')),
                created_by BIGINT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
                approved_by BIGINT REFERENCES users(id) ON DELETE RESTRICT,
                journal_entry_id BIGINT,
                created_at TIMESTAMPTZ NOT NULL,
                title VARCHAR(180) NOT NULL CHECK (length(title) <= 180 AND length(trim(title)) > 0),
                account_id BIGINT,
                deleted_at TIMESTAMPTZ,
                {$checks}
                CHECK (status = 'void' OR (approved_by IS NOT NULL) = (status IN ('approved','partly_paid','paid'))),
                CHECK (deleted_at IS NULL OR (status IN ('recorded','rejected') AND journal_entry_id IS NULL)),
                UNIQUE (clinic_id, id),
                UNIQUE (clinic_id, expense_no),
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id,id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, category_id) REFERENCES expense_categories(clinic_id,id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, supplier_id) REFERENCES suppliers(clinic_id,id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, journal_entry_id) REFERENCES journal_entries(clinic_id,id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, account_id) REFERENCES chart_of_accounts(clinic_id,id) ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX expenses_listing ON expenses(clinic_id,branch_id,expense_date,id)');
        foreach (['branch_id', 'category_id', 'supplier_id', 'journal_entry_id', 'account_id', 'currency_code', 'created_by', 'approved_by'] as $column) {
            DB::statement("CREATE INDEX expenses_{$column}_idx ON expenses({$column},clinic_id)");
        }

        // Settlement is disabled until expense_payments can prove the paid total.
        $invalid = "NEW.id <> OLD.id OR NEW.clinic_id <> OLD.clinic_id OR NEW.created_by <> OLD.created_by
            OR NEW.created_at <> OLD.created_at OR NEW.expense_no <> OLD.expense_no
            OR (NEW.journal_entry_id IS DISTINCT FROM OLD.journal_entry_id AND
                (OLD.journal_entry_id IS NOT NULL OR OLD.status <> 'approved' OR NEW.status <> 'approved'))
            OR (NEW.status <> OLD.status AND NOT (
                OLD.deleted_at IS NULL AND NEW.deleted_at IS NULL AND OLD.journal_entry_id IS NULL AND
                ((OLD.status = 'recorded' AND NEW.status IN ('approved','rejected','void'))
                OR (OLD.status = 'approved' AND NEW.status = 'void'))))
            OR (NEW.approved_by IS DISTINCT FROM OLD.approved_by AND NOT (OLD.status = 'recorded' AND NEW.status = 'approved'))";
        foreach (['branch_id', 'category_id', 'supplier_id', 'expense_date', 'currency_code', 'amount', 'description', 'title', 'account_id'] as $field) {
            $invalid .= " OR ((OLD.status <> 'recorded' OR NEW.status <> 'recorded' OR OLD.deleted_at IS NOT NULL
                OR NEW.deleted_at IS NOT NULL OR OLD.journal_entry_id IS NOT NULL) AND NEW.{$field} IS DISTINCT FROM OLD.{$field})";
        }
        $initial = "NEW.status <> 'recorded' OR NEW.deleted_at IS NOT NULL OR NEW.journal_entry_id IS NOT NULL";
        if ($sqlite) {
            DB::unprepared("CREATE TRIGGER expenses_initial BEFORE INSERT ON expenses WHEN {$initial}
                BEGIN SELECT RAISE(ABORT, 'Expenses must start recorded'); END");
            DB::unprepared("CREATE TRIGGER expenses_no_replace BEFORE INSERT ON expenses WHEN
                EXISTS (SELECT 1 FROM expenses WHERE id = NEW.id OR (clinic_id = NEW.clinic_id AND expense_no = NEW.expense_no))
                BEGIN SELECT RAISE(ABORT, 'UNIQUE constraint failed: expenses.clinic_id, expenses.expense_no'); END");
            DB::unprepared("CREATE TRIGGER expenses_guard BEFORE UPDATE ON expenses WHEN {$invalid}
                BEGIN SELECT RAISE(ABORT, 'Invalid expense change'); END");
            DB::unprepared("CREATE TRIGGER expenses_no_delete BEFORE DELETE ON expenses
                BEGIN SELECT RAISE(ABORT, 'Expenses must be archived'); END");
        } else {
            DB::unprepared("CREATE FUNCTION guard_expenses() RETURNS trigger LANGUAGE plpgsql AS \$\$
                BEGIN
                    IF TG_OP = 'DELETE' OR (TG_OP = 'INSERT' AND ({$initial})) OR (TG_OP = 'UPDATE' AND ({$invalid})) THEN
                        RAISE EXCEPTION 'Invalid expense change' USING ERRCODE = '23514';
                    END IF;
                    RETURN NEW;
                END;
                \$\$;
                CREATE TRIGGER expenses_guard BEFORE INSERT OR UPDATE OR DELETE ON expenses
                    FOR EACH ROW EXECUTE FUNCTION guard_expenses();");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS guard_expenses()');
        }
    }
};
