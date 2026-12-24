<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'pgsql'], true)) {
            throw new RuntimeException('The gender catalog requires SQLite or PostgreSQL.');
        }

        $boolean = $driver === 'sqlite' ? 'CHECK (is_active IN (0, 1))' : '';
        $code = $driver === 'sqlite'
            ? "instr(code, char(0)) = 0 AND code GLOB '[a-z]*' AND code NOT GLOB '*[^a-z0-9_]*'"
            : "code ~ '^[a-z][a-z0-9_]*$'";
        $name = $driver === 'sqlite'
            ? 'instr(english_name, char(0)) = 0 AND length(trim(english_name, char(9,10,11,12,13,32))) > 0'
            : "english_name ~ '[^[:space:]]'";
        DB::statement("CREATE TABLE genders (
            code VARCHAR(40) NOT NULL PRIMARY KEY CHECK (length(code) BETWEEN 1 AND 40 AND {$code}),
            english_name VARCHAR(160) NOT NULL CHECK (length(english_name) <= 160 AND {$name}),
            is_active BOOLEAN NOT NULL DEFAULT TRUE {$boolean}
        )");

        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER genders_code_immutable BEFORE UPDATE OF code ON genders
                WHEN OLD.code IS NOT NEW.code BEGIN SELECT RAISE(ABORT, 'Gender code is immutable'); END");
            DB::unprepared("CREATE TRIGGER genders_no_delete BEFORE DELETE ON genders
                BEGIN SELECT RAISE(ABORT, 'Gender records are retained'); END");
            DB::unprepared("CREATE TRIGGER genders_no_replace BEFORE INSERT ON genders
                WHEN EXISTS (SELECT 1 FROM genders WHERE code = NEW.code)
                BEGIN SELECT RAISE(ABORT, 'UNIQUE constraint failed: genders.code'); END");
        } else {
            DB::unprepared(<<<'SQL'
                CREATE FUNCTION guard_gender_identity() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    IF TG_OP <> 'UPDATE' OR OLD.code IS DISTINCT FROM NEW.code THEN
                        RAISE EXCEPTION 'Gender records and codes are retained';
                    END IF;
                    RETURN NEW;
                END;
                $$;
                CREATE TRIGGER genders_identity_guard BEFORE UPDATE OR DELETE ON genders
                FOR EACH ROW EXECUTE FUNCTION guard_gender_identity();
                CREATE TRIGGER genders_no_truncate BEFORE TRUNCATE ON genders
                FOR EACH STATEMENT EXECUTE FUNCTION guard_gender_identity();
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('genders');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION guard_gender_identity()');
        }
    }
};
