<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table 46: one display name and optional description per clinic service and language.
 * The composite key keeps a translation in its service's clinic, and a row never moves.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE clinic_service_translations (
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                clinic_service_id BIGINT NOT NULL,
                locale_code VARCHAR(20) NOT NULL REFERENCES locales (code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                display_name VARCHAR(180) NOT NULL CHECK (length(trim(display_name)) > 0 AND length(display_name) <= 180),
                description TEXT NULL CHECK (description IS NULL OR (length(trim(description)) > 0 AND length(description) <= 4000)),
                PRIMARY KEY (clinic_service_id, locale_code),
                FOREIGN KEY (clinic_id, clinic_service_id) REFERENCES clinic_services (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX clinic_service_translations_clinic_idx ON clinic_service_translations (clinic_id, clinic_service_id)');
        DB::statement('CREATE INDEX clinic_service_translations_locale_idx ON clinic_service_translations (locale_code)');

        $moved = 'OLD.clinic_id <> NEW.clinic_id OR OLD.clinic_service_id <> NEW.clinic_service_id OR OLD.locale_code <> NEW.locale_code';
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER clinic_service_translations_identity BEFORE UPDATE ON clinic_service_translations WHEN {$moved}
                BEGIN SELECT RAISE(ABORT, 'A translation cannot move'); END");

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_clinic_service_translations() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF {$moved} THEN RAISE EXCEPTION 'A translation cannot move' USING ERRCODE = '23514'; END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER clinic_service_translations_identity BEFORE UPDATE ON clinic_service_translations
                FOR EACH ROW EXECUTE FUNCTION guard_clinic_service_translations();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_service_translations');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION guard_clinic_service_translations()');
        }
    }
};
