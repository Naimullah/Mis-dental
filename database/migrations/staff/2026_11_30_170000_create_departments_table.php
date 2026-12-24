<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** T05.01: departments of a clinic. Deactivated rather than deleted, and never moved to another clinic. */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        $boolean = $sqlite ? 'CHECK (is_active IN (0, 1)),' : '';

        DB::statement(<<<SQL
            CREATE TABLE departments (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                name VARCHAR(120) NOT NULL CHECK (length(trim(name)) > 0 AND length(name) <= 120),
                is_active BOOLEAN NOT NULL DEFAULT TRUE,
                {$boolean}
                UNIQUE (clinic_id, id)
            )
            SQL);
        // SQLite folds only ASCII letters here; the service compares with full Unicode folding as well.
        DB::statement('CREATE UNIQUE INDEX departments_clinic_name_unique ON departments (clinic_id, lower(name))');

        if ($sqlite) {
            DB::unprepared("CREATE TRIGGER departments_identity BEFORE UPDATE ON departments
                WHEN OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id
                BEGIN SELECT RAISE(ABORT, 'A department cannot move'); END");
            DB::unprepared("CREATE TRIGGER departments_no_delete BEFORE DELETE ON departments
                BEGIN SELECT RAISE(ABORT, 'Departments are retained'); END");

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION guard_departments() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Departments are retained' USING ERRCODE = '23514';
                END IF;
                IF OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id THEN
                    RAISE EXCEPTION 'A department cannot move' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER departments_guard BEFORE UPDATE OR DELETE ON departments
                FOR EACH ROW EXECUTE FUNCTION guard_departments();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('departments');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION guard_departments()');
        }
    }
};
