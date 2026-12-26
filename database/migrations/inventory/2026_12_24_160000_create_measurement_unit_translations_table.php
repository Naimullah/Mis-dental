<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table 129: a measurement unit's name and short label per language, shared by every clinic. One row per unit and
 * language; a cleared translation is marked removed and typing it again restores the row. unit_code is as long as
 * the parent's code.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'pgsql'], true)) {
            throw new RuntimeException('Measurement unit translations require SQLite or PostgreSQL.');
        }
        $timestamp = $driver === 'sqlite' ? 'TIMESTAMP' : 'TIMESTAMPTZ';

        DB::statement(<<<SQL
            CREATE TABLE measurement_unit_translations (
                unit_code VARCHAR(40) NOT NULL REFERENCES measurement_units (code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                locale_code VARCHAR(20) NOT NULL REFERENCES locales (code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                display_name VARCHAR(120) NOT NULL CHECK (length(trim(display_name)) > 0 AND length(display_name) <= 120),
                short_label VARCHAR(30) NOT NULL CHECK (length(trim(short_label)) > 0 AND length(short_label) <= 30),
                deleted_at {$timestamp},
                PRIMARY KEY (unit_code, locale_code)
            )
            SQL);
        DB::statement('CREATE INDEX measurement_unit_translations_locale ON measurement_unit_translations (locale_code)');

        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER measurement_unit_translations_identity BEFORE UPDATE ON measurement_unit_translations
                WHEN NEW.unit_code IS NOT OLD.unit_code OR NEW.locale_code IS NOT OLD.locale_code
                BEGIN SELECT RAISE(ABORT, 'A translation keeps its unit and language'); END");
            DB::unprepared("CREATE TRIGGER measurement_unit_translations_no_delete BEFORE DELETE ON measurement_unit_translations
                BEGIN SELECT RAISE(ABORT, 'Translations are marked removed, not deleted'); END");

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION guard_measurement_unit_translations() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Translations are marked removed, not deleted' USING ERRCODE = '23514';
                END IF;
                IF (NEW.unit_code, NEW.locale_code) IS DISTINCT FROM (OLD.unit_code, OLD.locale_code) THEN
                    RAISE EXCEPTION 'A translation keeps its unit and language' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER measurement_unit_translations_guard BEFORE UPDATE OR DELETE ON measurement_unit_translations
                FOR EACH ROW EXECUTE FUNCTION guard_measurement_unit_translations();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('measurement_unit_translations');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS guard_measurement_unit_translations()');
        }
    }
};
