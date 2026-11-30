<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * T05.07: where an employee works, for [starts_on, ends_on] inclusive. It grants no system access.
 * Ended and cancelled rows are history; nothing is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        $checks = $sqlite ? "CHECK (is_primary IN (0, 1)),
            CHECK (date(starts_on, '+0 days') IS starts_on),
            CHECK (ends_on IS NULL OR date(ends_on, '+0 days') IS ends_on)," : '';

        DB::statement(<<<SQL
            CREATE TABLE employee_branch_assignments (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                employee_id BIGINT NOT NULL,
                branch_id BIGINT NOT NULL,
                position_id BIGINT NOT NULL,
                starts_on DATE NOT NULL,
                ends_on DATE NULL,
                is_primary BOOLEAN NOT NULL DEFAULT FALSE,
                status VARCHAR(12) NOT NULL CHECK (status IN ('active', 'ended', 'cancelled')),
                {$checks}
                CHECK (ends_on IS NULL OR ends_on >= starts_on),
                CHECK (status <> 'ended' OR ends_on IS NOT NULL),
                FOREIGN KEY (clinic_id, employee_id) REFERENCES employees (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, position_id) REFERENCES positions (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement("CREATE UNIQUE INDEX employee_assignments_one_primary ON employee_branch_assignments (employee_id) WHERE is_primary AND status = 'active'");
        DB::statement('CREATE INDEX employee_assignments_employee_idx ON employee_branch_assignments (clinic_id, employee_id, starts_on)');
        DB::statement('CREATE INDEX employee_assignments_branch_idx ON employee_branch_assignments (clinic_id, branch_id)');

        $distinct = $sqlite ? 'IS NOT' : 'IS DISTINCT FROM';
        $overlap = "NEW.status <> 'cancelled' AND EXISTS (SELECT 1 FROM employee_branch_assignments AS o
            WHERE o.id {$distinct} NEW.id AND o.employee_id = NEW.employee_id AND o.branch_id = NEW.branch_id AND o.status <> 'cancelled'
            AND (o.ends_on IS NULL OR NEW.starts_on <= o.ends_on) AND (NEW.ends_on IS NULL OR o.starts_on <= NEW.ends_on))";
        $frozen = "OLD.status <> 'active' OR OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id OR OLD.employee_id <> NEW.employee_id
            OR OLD.branch_id <> NEW.branch_id OR OLD.starts_on <> NEW.starts_on";

        if ($sqlite) {
            $abort = fn (string $name, string $event, string $when, string $message) => DB::unprepared(
                "CREATE TRIGGER employee_assignments_{$name} BEFORE {$event} ON employee_branch_assignments
                WHEN {$when} BEGIN SELECT RAISE(ABORT, '{$message}'); END",
            );
            $abort('overlap_insert', 'INSERT', $overlap, 'Assignments overlap');
            $abort('overlap_update', 'UPDATE', $overlap, 'Assignments overlap');
            $abort('history', 'UPDATE', $frozen, 'Assignment history cannot change');
            $abort('no_delete', 'DELETE', '1', 'Assignments are retained');

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_employee_assignments() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Assignments are retained' USING ERRCODE = '23514'; END IF;
                IF TG_OP = 'UPDATE' THEN
                    IF {$frozen} THEN RAISE EXCEPTION 'Assignment history cannot change' USING ERRCODE = '23514'; END IF;
                END IF;
                PERFORM pg_advisory_xact_lock(hashtextextended('employee-assignment:' || NEW.employee_id, 0));
                IF {$overlap} THEN RAISE EXCEPTION 'Assignments overlap' USING ERRCODE = '23P01'; END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER employee_assignments_guard BEFORE INSERT OR UPDATE OR DELETE ON employee_branch_assignments
                FOR EACH ROW EXECUTE FUNCTION guard_employee_assignments();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_branch_assignments');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION guard_employee_assignments()');
        }
    }
};
