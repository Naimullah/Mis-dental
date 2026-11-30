<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** T05.09 and T05.10: one name per department or position and language. */
return new class extends Migration
{
    private const TABLES = [
        'department_translations' => ['department_id', 'departments'],
        'position_translations' => ['position_id', 'positions'],
    ];

    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';

        foreach (self::TABLES as $table => [$key, $parent]) {
            DB::statement(<<<SQL
                CREATE TABLE {$table} (
                    clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    {$key} BIGINT NOT NULL,
                    locale_code VARCHAR(20) NOT NULL REFERENCES locales (code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    display_name VARCHAR(160) NOT NULL CHECK (length(trim(display_name)) > 0 AND length(display_name) <= 160),
                    PRIMARY KEY ({$key}, locale_code),
                    FOREIGN KEY (clinic_id, {$key}) REFERENCES {$parent} (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
                )
                SQL);
            DB::statement("CREATE INDEX {$table}_clinic_idx ON {$table} (clinic_id, {$key})");
            DB::statement("CREATE INDEX {$table}_locale_idx ON {$table} (locale_code)");

            $moved = "OLD.clinic_id <> NEW.clinic_id OR OLD.{$key} <> NEW.{$key} OR OLD.locale_code <> NEW.locale_code";
            if ($sqlite) {
                DB::unprepared("CREATE TRIGGER {$table}_identity BEFORE UPDATE ON {$table} WHEN {$moved}
                    BEGIN SELECT RAISE(ABORT, 'A translation cannot move'); END");

                continue;
            }

            DB::unprepared(<<<SQL
                CREATE FUNCTION guard_{$table}() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    IF {$moved} THEN RAISE EXCEPTION 'A translation cannot move' USING ERRCODE = '23514'; END IF;
                    RETURN NEW;
                END;
                $$;
                CREATE TRIGGER {$table}_identity BEFORE UPDATE ON {$table}
                    FOR EACH ROW EXECUTE FUNCTION guard_{$table}();
                SQL);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::TABLES) as $table) {
            Schema::dropIfExists($table);
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("DROP FUNCTION guard_{$table}()");
            }
        }
    }
};
