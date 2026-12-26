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
        $numbers = $sqlite ? "CHECK (typeof(gross_snapshot) IN ('integer','real') AND round(gross_snapshot,4) = gross_snapshot),
            CHECK (typeof(deduction_snapshot) IN ('integer','real') AND round(deduction_snapshot,4) = deduction_snapshot),
            CHECK (typeof(net_snapshot) IN ('integer','real') AND round(net_snapshot,4) = net_snapshot)," : '';
        $net = $sqlite ? 'round(gross_snapshot - deduction_snapshot, 4) = net_snapshot' : 'gross_snapshot - deduction_snapshot = net_snapshot';
        DB::statement(<<<SQL
            CREATE TABLE payrolls (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                period_id BIGINT NOT NULL,
                employee_id BIGINT NOT NULL,
                currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                status VARCHAR(40) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','approved','paid','reversed')),
                gross_snapshot NUMERIC(19,4) NOT NULL CHECK (gross_snapshot >= 0 AND gross_snapshot < 1000000000000000),
                deduction_snapshot NUMERIC(19,4) NOT NULL CHECK (deduction_snapshot >= 0 AND deduction_snapshot <= gross_snapshot),
                net_snapshot NUMERIC(19,4) NOT NULL,
                approved_by BIGINT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                approved_at TIMESTAMPTZ NULL,
                prepared_by BIGINT NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                {$numbers}
                CHECK ({$net}),
                CHECK ((approved_by IS NULL) = (approved_at IS NULL)),
                CHECK (status = 'reversed' OR (status = 'draft') = (approved_by IS NULL)),
                UNIQUE (clinic_id, id),
                FOREIGN KEY (clinic_id, period_id) REFERENCES payroll_periods (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, employee_id) REFERENCES employees (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement("CREATE UNIQUE INDEX payrolls_one_live ON payrolls (clinic_id, period_id, employee_id) WHERE status <> 'reversed'");
        DB::statement('CREATE INDEX payrolls_clinic_lookup_idx ON payrolls (clinic_id, period_id, employee_id, currency_code, approved_by)');
        DB::statement('CREATE INDEX payrolls_employee_idx ON payrolls (clinic_id, employee_id)');

        // PostgreSQL gets the constraints above only; its guards are not written yet.
        if (! $sqlite) {
            return;
        }

        $processing = "EXISTS (SELECT 1 FROM payroll_periods p WHERE p.clinic_id = NEW.clinic_id AND p.id = NEW.period_id
            AND p.status = 'processing' AND p.deleted_at IS NULL)";
        foreach ([
            'retain' => ['DELETE', 'payrolls', '1'],
            // INSERT OR REPLACE would otherwise remove a row without firing the delete guard.
            'replace' => ['INSERT', 'payrolls', "EXISTS (SELECT 1 FROM payrolls WHERE id = NEW.id OR (clinic_id = NEW.clinic_id
                AND period_id = NEW.period_id AND employee_id = NEW.employee_id AND status <> 'reversed'))"],
            'start' => ['INSERT', 'payrolls', "NEW.status <> 'draft' OR NOT {$processing}"],
            'identity' => ['UPDATE', 'payrolls', 'OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.period_id IS NOT NEW.period_id OR OLD.employee_id IS NOT NEW.employee_id'],
            'moves' => ['UPDATE', 'payrolls', "OLD.status <> NEW.status AND NOT (
                (OLD.status = 'draft' AND NEW.status IN ('approved','reversed'))
                OR (OLD.status = 'approved' AND NEW.status IN ('paid','reversed'))
                OR (OLD.status = 'paid' AND NEW.status = 'reversed'))"],
            'final' => ['UPDATE', 'payrolls', "OLD.status = 'reversed'"],
            'frozen' => ['UPDATE', 'payrolls', "NOT (OLD.status = 'draft' AND NEW.status = 'draft') AND (OLD.currency_code IS NOT NEW.currency_code OR OLD.gross_snapshot IS NOT NEW.gross_snapshot
                OR OLD.deduction_snapshot IS NOT NEW.deduction_snapshot OR OLD.net_snapshot IS NOT NEW.net_snapshot OR OLD.prepared_by IS NOT NEW.prepared_by)"],
            'approval' => ['UPDATE', 'payrolls', "NOT (OLD.status = 'draft' AND NEW.status = 'approved') AND (OLD.approved_by IS NOT NEW.approved_by OR OLD.approved_at IS NOT NEW.approved_at)"],
            'draft_period' => ['UPDATE', 'payrolls', "NEW.status = 'draft' AND NOT {$processing}"],
            'period_moves' => ['UPDATE', 'payroll_periods', "(OLD.status = 'processing' AND NEW.status = 'open'
                    AND EXISTS (SELECT 1 FROM payrolls WHERE clinic_id = OLD.clinic_id AND period_id = OLD.id))
                OR (OLD.status <> 'closed' AND NEW.status = 'closed'
                    AND EXISTS (SELECT 1 FROM payrolls WHERE clinic_id = OLD.clinic_id AND period_id = OLD.id AND status IN ('draft','approved')))"],
        ] as $name => [$event, $table, $condition]) {
            DB::unprepared("CREATE TRIGGER payrolls_{$name} BEFORE {$event} ON {$table} WHEN {$condition}
                BEGIN SELECT RAISE(ABORT, 'payrolls_{$name}'); END");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS payrolls_period_moves');
        }
        Schema::dropIfExists('payrolls');
    }
};
