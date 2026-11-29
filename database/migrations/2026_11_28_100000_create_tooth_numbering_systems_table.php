<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $codePattern = $sqlite
            ? "code GLOB '[a-z]*' AND code NOT GLOB '*[^a-z0-9_]*'"
            : "code ~ '^[a-z][a-z0-9_]*$'";
        $activeValues = $sqlite ? 'CHECK (is_active IN (0, 1))' : '';

        DB::statement(<<<SQL
            CREATE TABLE tooth_numbering_systems (
                code VARCHAR(32) NOT NULL PRIMARY KEY,
                name VARCHAR(120) NOT NULL,
                is_active BOOLEAN NOT NULL {$activeValues},
                CHECK (length(code) BETWEEN 1 AND 32 AND {$codePattern}),
                CHECK (length(trim(name)) > 0 AND length(name) <= 120),
                CHECK (code <> 'fdi' OR is_active)
            )
            SQL);

        if ($sqlite) {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER tooth_numbering_system_code_immutable BEFORE UPDATE ON tooth_numbering_systems
                WHEN OLD.code <> NEW.code
                BEGIN
                    SELECT RAISE(ABORT, 'Tooth numbering system code is immutable');
                END
                SQL);
        } else {
            DB::unprepared(<<<'SQL'
                CREATE FUNCTION enforce_tooth_numbering_system_code() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    RAISE EXCEPTION 'Tooth numbering system code is immutable' USING ERRCODE = '23514';
                END;
                $$
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER tooth_numbering_system_code_immutable BEFORE UPDATE ON tooth_numbering_systems
                FOR EACH ROW WHEN (OLD.code <> NEW.code)
                EXECUTE FUNCTION enforce_tooth_numbering_system_code()
                SQL);
        }

        DB::table('tooth_numbering_systems')->insert([
            ['code' => 'fdi', 'name' => 'FDI (ISO 3950)', 'is_active' => true],
            ['code' => 'universal', 'name' => 'Universal (ADA)', 'is_active' => true],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('tooth_numbering_systems');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION enforce_tooth_numbering_system_code()');
        }
    }
};
