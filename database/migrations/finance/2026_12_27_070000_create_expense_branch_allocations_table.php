<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Table 142: how one expense's cost is split between branches, as percentages that total 100. */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        $checks = $sqlite ? "CHECK (typeof(share_percent) IN ('integer','real') AND round(share_percent,5) = share_percent)," : '';
        DB::statement(<<<SQL
            CREATE TABLE expense_branch_allocations (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                expense_id BIGINT NOT NULL,
                branch_id BIGINT NOT NULL,
                share_percent NUMERIC(9,5) NOT NULL CHECK (share_percent > 0 AND share_percent <= 100),
                {$checks}
                UNIQUE (clinic_id, expense_id, branch_id),
                FOREIGN KEY (clinic_id, expense_id) REFERENCES expenses (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX expense_branch_allocations_branch_idx ON expense_branch_allocations (clinic_id, branch_id)');

        // PostgreSQL gets the constraints above only; its guards are not written yet.
        if (! $sqlite) {
            return;
        }

        $open = "EXISTS (SELECT 1 FROM expenses e WHERE e.clinic_id = %s.clinic_id AND e.id = %s.expense_id
            AND e.status = 'recorded' AND e.deleted_at IS NULL)";
        $newIsOpen = sprintf($open, 'NEW', 'NEW');
        $oldIsOpen = sprintf($open, 'OLD', 'OLD');
        // An active branch of the same legal entity as the expense's own branch.
        $eligible = "EXISTS (SELECT 1 FROM expenses e
            JOIN clinic_branches own ON own.clinic_id = e.clinic_id AND own.id = e.branch_id
            JOIN clinic_branches b ON b.clinic_id = e.clinic_id AND b.legal_entity_id = own.legal_entity_id
            WHERE e.clinic_id = NEW.clinic_id AND e.id = NEW.expense_id AND b.id = NEW.branch_id AND b.status = 'active')";
        $rows = 'SELECT 1 FROM expense_branch_allocations a WHERE a.clinic_id = OLD.clinic_id AND a.expense_id = OLD.id';
        foreach ([
            'start' => ['INSERT', 'expense_branch_allocations', "NOT {$newIsOpen} OR NOT {$eligible}"],
            // INSERT OR REPLACE would otherwise remove a row without firing the delete guard.
            'replace' => ['INSERT', 'expense_branch_allocations', 'EXISTS (SELECT 1 FROM expense_branch_allocations WHERE id = NEW.id
                OR (clinic_id = NEW.clinic_id AND expense_id = NEW.expense_id AND branch_id = NEW.branch_id))'],
            'identity' => ['UPDATE', 'expense_branch_allocations', 'OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id
                OR OLD.expense_id IS NOT NEW.expense_id OR OLD.branch_id IS NOT NEW.branch_id'],
            'edit' => ['UPDATE', 'expense_branch_allocations', "NOT {$oldIsOpen}"],
            'remove' => ['DELETE', 'expense_branch_allocations', "NOT {$oldIsOpen}"],
            'approve' => ['UPDATE', 'expenses', "OLD.status = 'recorded' AND NEW.status = 'approved' AND EXISTS ({$rows}) AND (
                (SELECT round(sum(share_percent), 5) FROM expense_branch_allocations x WHERE x.clinic_id = OLD.clinic_id AND x.expense_id = OLD.id) <> 100
                OR EXISTS ({$rows} AND NOT EXISTS (SELECT 1 FROM clinic_branches b
                    JOIN clinic_branches own ON own.clinic_id = b.clinic_id AND own.legal_entity_id = b.legal_entity_id
                    WHERE b.clinic_id = a.clinic_id AND b.id = a.branch_id AND b.status = 'active' AND own.id = NEW.branch_id)))"],
            'move' => ['UPDATE', 'expenses', "OLD.branch_id <> NEW.branch_id AND EXISTS ({$rows} AND NOT EXISTS (SELECT 1 FROM clinic_branches b
                JOIN clinic_branches own ON own.clinic_id = b.clinic_id AND own.legal_entity_id = b.legal_entity_id
                WHERE b.clinic_id = a.clinic_id AND b.id = a.branch_id AND own.id = NEW.branch_id))"],
        ] as $name => [$event, $table, $condition]) {
            DB::unprepared("CREATE TRIGGER expense_branch_allocations_{$name} BEFORE {$event} ON {$table} WHEN {$condition}
                BEGIN SELECT RAISE(ABORT, 'expense_branch_allocations_{$name}'); END");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS expense_branch_allocations_approve');
            DB::statement('DROP TRIGGER IF EXISTS expense_branch_allocations_move');
        }
        Schema::dropIfExists('expense_branch_allocations');
    }
};
