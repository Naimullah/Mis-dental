<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Table 122: one shared unit list. A unit keeps its code and is archived, never deleted. */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'pgsql'], true)) {
            throw new RuntimeException('Measurement units require SQLite or PostgreSQL.');
        }
        $sqlite = $driver === 'sqlite';
        $code = $sqlite ? "code GLOB '[a-z]*' AND code NOT GLOB '*[^a-z0-9_]*' AND length(code) <= 40" : "code ~ '^[a-z][a-z0-9_]{0,39}$'";
        $integer = $sqlite ? "typeof(\"precision\") = 'integer' AND " : '';
        $timestamp = $sqlite ? 'TIMESTAMP' : 'TIMESTAMPTZ';

        DB::statement(<<<SQL
            CREATE TABLE measurement_units (
                code VARCHAR(40) NOT NULL PRIMARY KEY CHECK ({$code}),
                name VARCHAR(180) NOT NULL CHECK (length(trim(name)) > 0 AND length(name) <= 180),
                dimension VARCHAR(40) NOT NULL CHECK (dimension IN ('count', 'mass', 'volume', 'length')),
                "precision" SMALLINT NOT NULL CHECK ({$integer}"precision" BETWEEN 0 AND 6),
                deleted_at {$timestamp}
            )
            SQL);

        if ($sqlite) {
            DB::unprepared("CREATE TRIGGER measurement_units_identity BEFORE UPDATE ON measurement_units
                WHEN NEW.code IS NOT OLD.code BEGIN SELECT RAISE(ABORT, 'A measurement unit keeps its code'); END");
            DB::unprepared("CREATE TRIGGER measurement_units_no_delete BEFORE DELETE ON measurement_units
                BEGIN SELECT RAISE(ABORT, 'Measurement units are archived, not deleted'); END");

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION guard_measurement_units() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Measurement units are archived, not deleted' USING ERRCODE = '23514';
                END IF;
                IF NEW.code IS DISTINCT FROM OLD.code THEN
                    RAISE EXCEPTION 'A measurement unit keeps its code' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER measurement_units_guard BEFORE UPDATE OR DELETE ON measurement_units
                FOR EACH ROW EXECUTE FUNCTION guard_measurement_units();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('measurement_units');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS guard_measurement_units()');
        }
    }
};
