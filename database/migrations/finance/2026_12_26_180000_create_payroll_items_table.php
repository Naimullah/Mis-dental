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
        $numbers = $sqlite ? "CHECK (typeof(amount) IN ('integer','real') AND round(amount,4) = amount)," : '';
        DB::statement(<<<SQL
            CREATE TABLE payroll_items (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                payroll_id BIGINT NOT NULL,
                item_type VARCHAR(40) NOT NULL CHECK (item_type IN ('allowance','overtime','bonus','commission','deduction')),
                description TEXT NULL CHECK (description IS NULL OR length(description) <= 500),
                amount NUMERIC(19,4) NOT NULL CHECK (amount > 0 AND amount < 1000000000000000),
                commission_entry_id BIGINT NULL,
                {$numbers}
                CHECK ((item_type = 'commission') = (commission_entry_id IS NOT NULL)),
                CHECK (item_type <> 'deduction' OR (description IS NOT NULL AND length(trim(description)) > 0)),
                UNIQUE (clinic_id, id),
                FOREIGN KEY (clinic_id, payroll_id) REFERENCES payrolls (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, commission_entry_id) REFERENCES doctor_commission_entries (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX payroll_items_lookup_idx ON payroll_items (clinic_id, payroll_id, commission_entry_id)');
        DB::statement('CREATE INDEX payroll_items_commission_idx ON payroll_items (clinic_id, commission_entry_id)');

        // PostgreSQL gets the constraints above only; its guards are not written yet.
        if (! $sqlite) {
            return;
        }

        $draft = "EXISTS (SELECT 1 FROM payrolls p WHERE p.clinic_id = NEW.clinic_id AND p.id = NEW.payroll_id AND p.status = 'draft')";
        $wasDraft = "EXISTS (SELECT 1 FROM payrolls p WHERE p.clinic_id = OLD.clinic_id AND p.id = OLD.payroll_id AND p.status = 'draft')";
        // The entry is approved, belongs to this employee and legal entity, and its amount is copied as it is.
        $matches = "EXISTS (SELECT 1 FROM doctor_commission_entries e
            JOIN dentists d ON d.clinic_id = e.clinic_id AND d.id = e.dentist_id
            JOIN clinic_branches b ON b.clinic_id = e.clinic_id AND b.id = e.branch_id
            JOIN payrolls p ON p.clinic_id = e.clinic_id AND p.id = NEW.payroll_id
            JOIN payroll_periods pp ON pp.clinic_id = p.clinic_id AND pp.id = p.period_id
            WHERE e.clinic_id = NEW.clinic_id AND e.id = NEW.commission_entry_id AND e.status = 'approved'
            AND d.employee_id = p.employee_id AND e.currency_code = p.currency_code AND e.earned_amount = NEW.amount
            AND b.legal_entity_id = pp.legal_entity_id AND e.accrued_on <= pp.end_date)";
        $linked = 'SELECT 1 FROM payroll_items i JOIN payrolls p ON p.clinic_id = i.clinic_id AND p.id = i.payroll_id
            WHERE i.clinic_id = NEW.clinic_id AND i.commission_entry_id = ';

        foreach ([
            'start' => ['INSERT', 'payroll_items', "NOT {$draft}"],
            // INSERT OR REPLACE would otherwise remove a row without firing the delete guard.
            'replace' => ['INSERT', 'payroll_items', 'EXISTS (SELECT 1 FROM payroll_items WHERE id = NEW.id)'],
            'once' => ['INSERT', 'payroll_items', "NEW.commission_entry_id IS NOT NULL AND EXISTS ({$linked}NEW.commission_entry_id AND p.status <> 'reversed')"],
            'source' => ['INSERT', 'payroll_items', "NEW.item_type = 'commission' AND NOT {$matches}"],
            'identity' => ['UPDATE', 'payroll_items', 'OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id
                OR OLD.payroll_id IS NOT NEW.payroll_id OR OLD.commission_entry_id IS NOT NEW.commission_entry_id'],
            'edit' => ['UPDATE', 'payroll_items', "NOT {$wasDraft}"],
            'amount' => ['UPDATE', 'payroll_items', 'OLD.commission_entry_id IS NOT NULL AND OLD.amount IS NOT NEW.amount'],
            'remove' => ['DELETE', 'payroll_items', "NOT {$wasDraft}"],
            // While an unfinished payroll holds a commission, only that payroll may settle it.
            'commission_held' => ['UPDATE', 'doctor_commission_entries', "OLD.status <> NEW.status AND EXISTS ({$linked}OLD.id AND p.status IN ('draft','approved'))"],
        ] as $name => [$event, $table, $condition]) {
            DB::unprepared("CREATE TRIGGER payroll_items_{$name} BEFORE {$event} ON {$table} WHEN {$condition}
                BEGIN SELECT RAISE(ABORT, 'payroll_items_{$name}'); END");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS payroll_items_commission_held');
        }
        Schema::dropIfExists('payroll_items');
    }
};
