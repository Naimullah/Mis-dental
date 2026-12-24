<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Table 089 country_locales: additive guards, no table rebuild. The default flag must be a real boolean (SQLite stores
 * any value in a BOOLEAN column; PostgreSQL already refuses it) and a link's country and language never change (remove
 * the link and add another). The keys, the foreign keys and the one-default-per-country index are unchanged. The
 * PostgreSQL branch follows the other catalog guards but has not been run (no PostgreSQL server on this machine).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER country_locales_flag_insert BEFORE INSERT ON country_locales
                WHEN typeof(NEW.is_default) <> 'integer' OR NEW.is_default NOT IN (0, 1)
                BEGIN SELECT RAISE(ABORT, 'The default flag must be 0 or 1'); END;
                CREATE TRIGGER country_locales_flag_update BEFORE UPDATE ON country_locales
                WHEN typeof(NEW.is_default) <> 'integer' OR NEW.is_default NOT IN (0, 1)
                BEGIN SELECT RAISE(ABORT, 'The default flag must be 0 or 1'); END;
                CREATE TRIGGER country_locales_keys_fixed BEFORE UPDATE ON country_locales
                WHEN OLD.country_code IS NOT NEW.country_code OR OLD.locale_code IS NOT NEW.locale_code
                BEGIN SELECT RAISE(ABORT, 'A country language link is never re-keyed; remove it and add another'); END;
                SQL);

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION refuse_country_locale_rekey() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'A country language link is never re-keyed; remove it and add another' USING ERRCODE = '23514';
            END;
            $$
            SQL);
        DB::statement('CREATE TRIGGER country_locales_keys_fixed BEFORE UPDATE OF country_code, locale_code ON country_locales FOR EACH ROW WHEN (OLD.country_code IS DISTINCT FROM NEW.country_code OR OLD.locale_code IS DISTINCT FROM NEW.locale_code) EXECUTE FUNCTION refuse_country_locale_rekey()');
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            foreach (['country_locales_flag_insert', 'country_locales_flag_update', 'country_locales_keys_fixed'] as $trigger) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger};");
            }

            return;
        }

        DB::statement('DROP TRIGGER IF EXISTS country_locales_keys_fixed ON country_locales');
        DB::statement('DROP FUNCTION IF EXISTS refuse_country_locale_rekey()');
    }
};
