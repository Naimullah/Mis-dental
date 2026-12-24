<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table 109: the global list of dental specialties. A code is uppercase, unique and never changes; a specialty is
 * deactivated, never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        $code = $sqlite
            ? "length(code) BETWEEN 2 AND 40 AND substr(code, 1, 1) GLOB '[A-Z]' AND code NOT GLOB '*[^A-Z0-9_]*'"
            : "code ~ '^[A-Z][A-Z0-9_]{1,39}$'";

        DB::statement(<<<SQL
            CREATE TABLE specialties (
                id {$id},
                code VARCHAR(40) NOT NULL CHECK ({$code}),
                name VARCHAR(180) NOT NULL CHECK (length(trim(name)) > 0 AND length(name) <= 180),
                is_active BOOLEAN NOT NULL DEFAULT TRUE CHECK (is_active IN (FALSE, TRUE))
            )
            SQL);
        // Codes can only be uppercase, so this index is also unique ignoring case.
        DB::statement('CREATE UNIQUE INDEX specialties_code_unique ON specialties (code)');

        if ($sqlite) {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER specialties_identity BEFORE UPDATE ON specialties
                WHEN NEW.id IS NOT OLD.id OR NEW.code IS NOT OLD.code
                BEGIN
                    SELECT RAISE(ABORT, 'Specialty code is immutable');
                END
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER specialties_no_delete BEFORE DELETE ON specialties
                BEGIN
                    SELECT RAISE(ABORT, 'Specialties are deactivated, not deleted');
                END
                SQL);

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION guard_specialties() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Specialties are deactivated, not deleted' USING ERRCODE = '23514';
                END IF;
                IF NEW.id IS DISTINCT FROM OLD.id OR NEW.code IS DISTINCT FROM OLD.code THEN
                    RAISE EXCEPTION 'Specialty code is immutable' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER specialties_guard BEFORE UPDATE OR DELETE ON specialties
                FOR EACH ROW EXECUTE FUNCTION guard_specialties();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('specialties');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS guard_specialties()');
        }
    }
};
