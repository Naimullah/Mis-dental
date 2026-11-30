<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * T05.05 dentists (the professional profile of an employee) and T05.08 their branch assignments.
 * Nothing is deleted; ownership never changes; ended and cancelled assignments are history.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        $timestamp = $sqlite ? 'DATETIME' : 'TIMESTAMPTZ';
        $date = fn (string $column): string => $sqlite ? "CHECK ({$column} IS NULL OR date({$column}, '+0 days') IS {$column})," : '';

        DB::statement(<<<SQL
            CREATE TABLE dentists (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                employee_id BIGINT NOT NULL,
                professional_registration_no VARCHAR(64) NOT NULL CHECK (length(trim(professional_registration_no)) BETWEEN 1 AND 64),
                license_country_code CHAR(2) NOT NULL REFERENCES countries (iso2) ON UPDATE RESTRICT ON DELETE RESTRICT,
                license_type_id BIGINT NOT NULL,
                license_valid_until DATE NULL,
                professional_status VARCHAR(12) NOT NULL CHECK (professional_status IN ('active', 'suspended', 'inactive')),
                created_at {$timestamp} NOT NULL DEFAULT CURRENT_TIMESTAMP,
                {$date('license_valid_until')}
                FOREIGN KEY (clinic_id, employee_id) REFERENCES employees (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (license_country_code, license_type_id) REFERENCES license_types (country_code, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (employee_id),
                UNIQUE (clinic_id, id)
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX dentists_registration_unique ON dentists (license_country_code, lower(professional_registration_no))');
        DB::statement('CREATE INDEX dentists_clinic_idx ON dentists (clinic_id, professional_status)');

        DB::statement(<<<SQL
            CREATE TABLE dentist_branch_assignments (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                dentist_id BIGINT NOT NULL,
                branch_id BIGINT NOT NULL,
                starts_on DATE NOT NULL,
                ends_on DATE NULL,
                status VARCHAR(12) NOT NULL CHECK (status IN ('active', 'ended', 'cancelled')),
                {$date('starts_on')}
                {$date('ends_on')}
                CHECK (ends_on IS NULL OR ends_on >= starts_on),
                CHECK (status <> 'ended' OR ends_on IS NOT NULL),
                FOREIGN KEY (clinic_id, dentist_id) REFERENCES dentists (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX dentist_assignments_dentist_idx ON dentist_branch_assignments (clinic_id, dentist_id, starts_on)');
        DB::statement('CREATE INDEX dentist_assignments_branch_idx ON dentist_branch_assignments (clinic_id, branch_id)');

        $notPractitioner = "NOT EXISTS (SELECT 1 FROM license_types WHERE id = NEW.license_type_id AND applies_to = 'practitioner')";
        $identity = 'OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id OR OLD.employee_id <> NEW.employee_id OR OLD.created_at <> NEW.created_at';
        $distinct = $sqlite ? 'IS NOT' : 'IS DISTINCT FROM';
        $overlap = "NEW.status <> 'cancelled' AND EXISTS (SELECT 1 FROM dentist_branch_assignments AS o
            WHERE o.id {$distinct} NEW.id AND o.dentist_id = NEW.dentist_id AND o.branch_id = NEW.branch_id AND o.status <> 'cancelled'
            AND (o.ends_on IS NULL OR NEW.starts_on <= o.ends_on) AND (NEW.ends_on IS NULL OR o.starts_on <= NEW.ends_on))";
        $frozen = "OLD.status <> 'active' OR OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id OR OLD.dentist_id <> NEW.dentist_id
            OR OLD.branch_id <> NEW.branch_id OR OLD.starts_on <> NEW.starts_on";

        if ($sqlite) {
            $abort = fn (string $name, string $event, string $table, string $when, string $message) => DB::unprepared(
                "CREATE TRIGGER {$name} BEFORE {$event} ON {$table} WHEN {$when} BEGIN SELECT RAISE(ABORT, '{$message}'); END",
            );
            $abort('dentists_type_insert', 'INSERT', 'dentists', $notPractitioner, 'A practitioner license type is required');
            $abort('dentists_type_update', 'UPDATE OF license_type_id', 'dentists', $notPractitioner, 'A practitioner license type is required');
            $abort('dentists_identity', 'UPDATE', 'dentists', $identity, 'Dentist identity is immutable');
            $abort('dentists_no_delete', 'DELETE', 'dentists', '1', 'Dentists are retained');
            $abort('dentist_assignments_overlap_insert', 'INSERT', 'dentist_branch_assignments', $overlap, 'Assignments overlap');
            $abort('dentist_assignments_overlap_update', 'UPDATE', 'dentist_branch_assignments', $overlap, 'Assignments overlap');
            $abort('dentist_assignments_history', 'UPDATE', 'dentist_branch_assignments', $frozen, 'Assignment history cannot change');
            $abort('dentist_assignments_no_delete', 'DELETE', 'dentist_branch_assignments', '1', 'Assignments are retained');

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_dentists() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Dentists are retained' USING ERRCODE = '23514'; END IF;
                IF TG_OP = 'UPDATE' THEN
                    IF {$identity} THEN RAISE EXCEPTION 'Dentist identity is immutable' USING ERRCODE = '23514'; END IF;
                END IF;
                IF {$notPractitioner} THEN RAISE EXCEPTION 'A practitioner license type is required' USING ERRCODE = '23514'; END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER dentists_guard BEFORE INSERT OR UPDATE OR DELETE ON dentists
                FOR EACH ROW EXECUTE FUNCTION guard_dentists();
            CREATE FUNCTION guard_dentist_assignments() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Assignments are retained' USING ERRCODE = '23514'; END IF;
                IF TG_OP = 'UPDATE' THEN
                    IF {$frozen} THEN RAISE EXCEPTION 'Assignment history cannot change' USING ERRCODE = '23514'; END IF;
                END IF;
                PERFORM pg_advisory_xact_lock(hashtextextended('dentist-assignment:' || NEW.dentist_id, 0));
                IF {$overlap} THEN RAISE EXCEPTION 'Assignments overlap' USING ERRCODE = '23P01'; END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER dentist_assignments_guard BEFORE INSERT OR UPDATE OR DELETE ON dentist_branch_assignments
                FOR EACH ROW EXECUTE FUNCTION guard_dentist_assignments();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('dentist_branch_assignments');
        Schema::dropIfExists('dentists');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION guard_dentist_assignments()');
            DB::statement('DROP FUNCTION guard_dentists()');
        }
    }
};
