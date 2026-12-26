<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Table 136: how one payroll's cost is split between branches, as percentages that total 100. */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        $checks = $sqlite ? "CHECK (typeof(share_percent) IN ('integer','real') AND round(share_percent,5) = share_percent)," : '';
        DB::statement(<<<SQL
            CREATE TABLE payroll_branch_allocations (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                payroll_id BIGINT NOT NULL,
                branch_id BIGINT NOT NULL,
                share_percent NUMERIC(9,5) NOT NULL CHECK (share_percent > 0 AND share_percent <= 100),
                {$checks}
                UNIQUE (clinic_id, payroll_id, branch_id),
                FOREIGN KEY (clinic_id, payroll_id) REFERENCES payrolls (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX payroll_branch_allocations_branch_idx ON payroll_branch_allocations (clinic_id, branch_id)');

        // PostgreSQL gets the constraints above only; its guards are not written yet.
        if (! $sqlite) {
            return;
        }

        $newIsDraft = "EXISTS (SELECT 1 FROM payrolls p WHERE p.clinic_id = NEW.clinic_id AND p.id = NEW.payroll_id AND p.status = 'draft')";
        $oldIsDraft = "EXISTS (SELECT 1 FROM payrolls p WHERE p.clinic_id = OLD.clinic_id AND p.id = OLD.payroll_id AND p.status = 'draft')";
        foreach ([
            'start' => ['INSERT', 'payroll_branch_allocations', "NOT {$newIsDraft}"],
            // INSERT OR REPLACE would otherwise remove a row without firing the delete guard.
            'replace' => ['INSERT', 'payroll_branch_allocations', 'EXISTS (SELECT 1 FROM payroll_branch_allocations WHERE id = NEW.id
                OR (clinic_id = NEW.clinic_id AND payroll_id = NEW.payroll_id AND branch_id = NEW.branch_id))'],
            'identity' => ['UPDATE', 'payroll_branch_allocations', 'OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id
                OR OLD.payroll_id IS NOT NEW.payroll_id OR OLD.branch_id IS NOT NEW.branch_id'],
            'edit' => ['UPDATE', 'payroll_branch_allocations', "NOT {$oldIsDraft}"],
            'remove' => ['DELETE', 'payroll_branch_allocations', "NOT {$oldIsDraft}"],
            'total' => ['UPDATE', 'payrolls', "OLD.status = 'draft' AND NEW.status = 'approved'
                AND (SELECT round(sum(share_percent), 5) FROM payroll_branch_allocations WHERE clinic_id = OLD.clinic_id AND payroll_id = OLD.id) <> 100"],
        ] as $name => [$event, $table, $condition]) {
            DB::unprepared("CREATE TRIGGER payroll_branch_allocations_{$name} BEFORE {$event} ON {$table} WHEN {$condition}
                BEGIN SELECT RAISE(ABORT, 'payroll_branch_allocations_{$name}'); END");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS payroll_branch_allocations_total');
        }
        Schema::dropIfExists('payroll_branch_allocations');
    }
};
