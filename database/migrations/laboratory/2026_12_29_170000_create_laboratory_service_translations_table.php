<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Table 154. Retain one row per laboratory service and locale, including archived translations. */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'pgsql'], true)) {
            throw new RuntimeException('Laboratory service translations require SQLite or PostgreSQL.');
        }
        $timestamp = $driver === 'sqlite' ? 'TIMESTAMP' : 'TIMESTAMPTZ';

        DB::statement(<<<SQL
            CREATE TABLE laboratory_service_translations (
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                lab_service_id BIGINT NOT NULL REFERENCES laboratory_service_catalog (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                locale_code VARCHAR(20) NOT NULL CHECK (length(locale_code) BETWEEN 1 AND 20) REFERENCES locales (code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                display_name VARCHAR(180) NOT NULL CHECK (length(trim(display_name)) > 0 AND length(display_name) <= 180),
                description TEXT,
                deleted_at {$timestamp},
                PRIMARY KEY (lab_service_id, locale_code),
                FOREIGN KEY (clinic_id, lab_service_id) REFERENCES laboratory_service_catalog (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX laboratory_service_translations_clinic ON laboratory_service_translations (clinic_id, lab_service_id)');
        DB::statement('CREATE INDEX laboratory_service_translations_locale ON laboratory_service_translations (locale_code)');

        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER laboratory_service_translations_identity BEFORE UPDATE ON laboratory_service_translations
                WHEN NEW.clinic_id IS NOT OLD.clinic_id OR NEW.lab_service_id IS NOT OLD.lab_service_id OR NEW.locale_code IS NOT OLD.locale_code
                BEGIN SELECT RAISE(ABORT, 'A translation keeps its clinic, service and language'); END");
            DB::unprepared("CREATE TRIGGER laboratory_service_translations_no_delete BEFORE DELETE ON laboratory_service_translations
                BEGIN SELECT RAISE(ABORT, 'Translations are marked removed, not deleted'); END");
            DB::unprepared("CREATE TRIGGER laboratory_service_translations_no_replace BEFORE INSERT ON laboratory_service_translations
                WHEN EXISTS (SELECT 1 FROM laboratory_service_translations WHERE lab_service_id = NEW.lab_service_id AND locale_code = NEW.locale_code)
                BEGIN SELECT RAISE(ABORT, 'UNIQUE constraint failed: one translation per service and language'); END");

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION guard_laboratory_service_translations() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Translations are marked removed, not deleted' USING ERRCODE = '23514';
                END IF;
                IF (NEW.clinic_id, NEW.lab_service_id, NEW.locale_code) IS DISTINCT FROM (OLD.clinic_id, OLD.lab_service_id, OLD.locale_code) THEN
                    RAISE EXCEPTION 'A translation keeps its clinic, service and language' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER laboratory_service_translations_guard BEFORE UPDATE OR DELETE ON laboratory_service_translations
                FOR EACH ROW EXECUTE FUNCTION guard_laboratory_service_translations();
            SQL);
    }

    public function down(): void
    {
        if (Schema::hasTable('laboratory_service_translations') && DB::table('laboratory_service_translations')->exists()) {
            throw new RuntimeException('Laboratory service translations hold records; the table is not dropped.');
        }
        Schema::dropIfExists('laboratory_service_translations');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS guard_laboratory_service_translations()');
        }
    }
};
