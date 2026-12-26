<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Table 135: templates of expected expenses. A template is not itself a paid expense. */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        $checks = $sqlite ? "CHECK (typeof(expected_amount) IN ('integer','real') AND round(expected_amount,4) = expected_amount),
            CHECK (date(starts_on,'+0 days') IS starts_on),
            CHECK (date(next_due_on,'+0 days') IS next_due_on)," : '';
        DB::statement(<<<SQL
            CREATE TABLE recurring_expenses (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id BIGINT NULL,
                category_id BIGINT NOT NULL,
                title VARCHAR(180) NOT NULL CHECK (length(trim(title)) > 0 AND length(title) <= 180),
                expected_amount NUMERIC(19,4) NOT NULL CHECK (expected_amount > 0 AND expected_amount < 1000000000000000),
                currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                frequency VARCHAR(40) NOT NULL CHECK (frequency IN ('weekly','monthly','quarterly','yearly')),
                starts_on DATE NOT NULL,
                next_due_on DATE NOT NULL,
                is_active BOOLEAN NOT NULL DEFAULT TRUE CHECK (is_active IN (FALSE, TRUE)),
                deleted_at TIMESTAMPTZ NULL,
                {$checks}
                CHECK (next_due_on >= starts_on),
                UNIQUE (clinic_id, id),
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, category_id) REFERENCES expense_categories (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX recurring_expenses_live_title ON recurring_expenses (clinic_id, COALESCE(branch_id, 0), lower(title)) WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX recurring_expenses_lookup_idx ON recurring_expenses (clinic_id, branch_id, category_id, currency_code)');
        DB::statement('CREATE INDEX recurring_expenses_due_idx ON recurring_expenses (clinic_id, next_due_on)');

        // PostgreSQL gets the constraints above only; its guards are not written yet.
        if (! $sqlite) {
            return;
        }

        foreach ([
            'retain' => ['DELETE', '1'],
            // INSERT OR REPLACE would otherwise remove a row without firing the delete guard.
            'replace' => ['INSERT', 'EXISTS (SELECT 1 FROM recurring_expenses WHERE id = NEW.id OR (NEW.deleted_at IS NULL AND deleted_at IS NULL
                AND clinic_id = NEW.clinic_id AND COALESCE(branch_id, 0) = COALESCE(NEW.branch_id, 0) AND lower(title) = lower(NEW.title)))'],
            'identity' => ['UPDATE', 'OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id'],
        ] as $name => [$event, $condition]) {
            DB::unprepared("CREATE TRIGGER recurring_expenses_{$name} BEFORE {$event} ON recurring_expenses WHEN {$condition}
                BEGIN SELECT RAISE(ABORT, 'recurring_expenses_{$name}'); END");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('recurring_expenses');
    }
};
