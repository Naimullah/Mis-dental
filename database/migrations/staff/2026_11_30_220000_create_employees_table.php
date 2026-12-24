<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * T05.03: staff and contracted professionals of one clinic. Rows are never deleted, the clinic
 * and employee number never change, and a terminated record stays terminated.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        $timestamp = $sqlite ? 'DATETIME' : 'TIMESTAMPTZ';
        $dates = $sqlite ? "CHECK (date(hire_date, '+0 days') IS hire_date)," : '';

        // A position must belong to the employee's own department, so the key includes it.
        DB::statement('CREATE UNIQUE INDEX positions_clinic_department_id_unique ON positions (clinic_id, department_id, id)');
        DB::statement(<<<SQL
            CREATE TABLE employees (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                employee_no VARCHAR(32) NOT NULL CHECK (length(trim(employee_no)) BETWEEN 1 AND 32),
                user_id BIGINT NULL REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                department_id BIGINT NOT NULL,
                position_id BIGINT NOT NULL,
                first_name VARCHAR(100) NOT NULL CHECK (length(trim(first_name)) > 0 AND length(first_name) <= 100),
                last_name VARCHAR(100) NOT NULL CHECK (length(trim(last_name)) > 0 AND length(last_name) <= 100),
                hire_date DATE NOT NULL,
                employment_type VARCHAR(20) NOT NULL CHECK (employment_type IN ('permanent', 'fixed_term', 'contract', 'visiting')),
                status VARCHAR(20) NOT NULL CHECK (status IN ('active', 'on_leave', 'suspended', 'terminated')),
                created_at {$timestamp} NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at {$timestamp} NOT NULL DEFAULT CURRENT_TIMESTAMP,
                {$dates}
                FOREIGN KEY (clinic_id, department_id) REFERENCES departments (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, department_id, position_id) REFERENCES positions (clinic_id, department_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (clinic_id, id),
                UNIQUE (clinic_id, employee_no),
                UNIQUE (user_id)
            )
            SQL);
        DB::statement('CREATE INDEX employees_department_idx ON employees (clinic_id, department_id, position_id)');

        // The linked account must be a clinic account that belongs to no other clinic.
        $badUser = "NEW.user_id IS NOT NULL AND (NOT EXISTS (SELECT 1 FROM users WHERE id = NEW.user_id AND scope = 'clinic')
            OR EXISTS (SELECT 1 FROM user_branch_memberships WHERE user_id = NEW.user_id AND clinic_id <> NEW.clinic_id))";
        $identity = 'OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id OR OLD.employee_no <> NEW.employee_no';
        $otherClinic = 'EXISTS (SELECT 1 FROM employees WHERE user_id = NEW.user_id AND clinic_id <> NEW.clinic_id)';

        if ($sqlite) {
            $abort = fn (string $name, string $event, string $table, string $when, string $message) => DB::unprepared(
                "CREATE TRIGGER {$name} BEFORE {$event} ON {$table} WHEN {$when} BEGIN SELECT RAISE(ABORT, '{$message}'); END",
            );
            $abort('employees_user_insert', 'INSERT', 'employees', $badUser, 'Invalid employee user link');
            $abort('employees_user_update', 'UPDATE OF user_id', 'employees', $badUser, 'Invalid employee user link');
            $abort('employees_identity', 'UPDATE', 'employees', $identity, 'Employee identity is immutable');
            $abort('employees_terminated', 'UPDATE', 'employees', "OLD.status = 'terminated'", 'A terminated employee record is final');
            $abort('employees_no_delete', 'DELETE', 'employees', '1', 'Employees are retained');
            $abort('memberships_employee_clinic', 'INSERT', 'user_branch_memberships', $otherClinic, 'A user belongs to one clinic.');

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_employees() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Employees are retained' USING ERRCODE = '23514'; END IF;
                IF TG_OP = 'UPDATE' THEN
                    IF {$identity} THEN RAISE EXCEPTION 'Employee identity is immutable' USING ERRCODE = '23514'; END IF;
                    IF OLD.status = 'terminated' THEN RAISE EXCEPTION 'A terminated employee record is final' USING ERRCODE = '23514'; END IF;
                END IF;
                IF NEW.user_id IS NOT NULL THEN
                    PERFORM pg_advisory_xact_lock(hashtextextended('membership-clinic:' || NEW.user_id, 0));
                    IF (TG_OP = 'INSERT' OR OLD.user_id IS DISTINCT FROM NEW.user_id) AND {$badUser}
                    THEN RAISE EXCEPTION 'Invalid employee user link' USING ERRCODE = '23514'; END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER employees_guard BEFORE INSERT OR UPDATE OR DELETE ON employees
                FOR EACH ROW EXECUTE FUNCTION guard_employees();
            CREATE FUNCTION guard_membership_employee_clinic() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM pg_advisory_xact_lock(hashtextextended('membership-clinic:' || NEW.user_id, 0));
                IF {$otherClinic} THEN RAISE EXCEPTION 'A user belongs to one clinic.' USING ERRCODE = '23514'; END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER memberships_employee_clinic BEFORE INSERT ON user_branch_memberships
                FOR EACH ROW EXECUTE FUNCTION guard_membership_employee_clinic();
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER memberships_employee_clinic');
        } else {
            DB::statement('DROP TRIGGER memberships_employee_clinic ON user_branch_memberships');
            DB::statement('DROP FUNCTION guard_membership_employee_clinic()');
        }
        Schema::dropIfExists('employees');
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('DROP FUNCTION guard_employees()');
        }
        DB::statement('DROP INDEX positions_clinic_department_id_unique');
    }
};
