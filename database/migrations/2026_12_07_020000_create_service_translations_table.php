<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Table 44: one display name and optional description per service and language. A row never moves to another service or language. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE service_translations (
                service_id BIGINT NOT NULL REFERENCES services (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                locale_code VARCHAR(20) NOT NULL REFERENCES locales (code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                display_name VARCHAR(180) NOT NULL CHECK (length(trim(display_name)) > 0 AND length(display_name) <= 180),
                description TEXT NULL CHECK (description IS NULL OR (length(trim(description)) > 0 AND length(description) <= 4000)),
                PRIMARY KEY (service_id, locale_code)
            )
            SQL);
        DB::statement('CREATE INDEX service_translations_locale_idx ON service_translations (locale_code)');

        $moved = 'OLD.service_id <> NEW.service_id OR OLD.locale_code <> NEW.locale_code';
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER service_translations_identity BEFORE UPDATE ON service_translations WHEN {$moved}
                BEGIN SELECT RAISE(ABORT, 'A translation cannot move'); END");

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_service_translations() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF {$moved} THEN RAISE EXCEPTION 'A translation cannot move' USING ERRCODE = '23514'; END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER service_translations_identity BEFORE UPDATE ON service_translations
                FOR EACH ROW EXECUTE FUNCTION guard_service_translations();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('service_translations');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION guard_service_translations()');
        }
    }
};
