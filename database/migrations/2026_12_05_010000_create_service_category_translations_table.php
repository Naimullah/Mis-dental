<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Table 42: one display name per service category and language. A row never moves to another category or language. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE service_category_translations (
                category_id BIGINT NOT NULL REFERENCES service_categories (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                locale_code VARCHAR(20) NOT NULL REFERENCES locales (code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                display_name VARCHAR(160) NOT NULL CHECK (length(trim(display_name)) > 0 AND length(display_name) <= 160),
                PRIMARY KEY (category_id, locale_code)
            )
            SQL);
        DB::statement('CREATE INDEX service_category_translations_locale_idx ON service_category_translations (locale_code)');

        $moved = 'OLD.category_id <> NEW.category_id OR OLD.locale_code <> NEW.locale_code';
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER service_category_translations_identity BEFORE UPDATE ON service_category_translations WHEN {$moved}
                BEGIN SELECT RAISE(ABORT, 'A translation cannot move'); END");

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_service_category_translations() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF {$moved} THEN RAISE EXCEPTION 'A translation cannot move' USING ERRCODE = '23514'; END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER service_category_translations_identity BEFORE UPDATE ON service_category_translations
                FOR EACH ROW EXECUTE FUNCTION guard_service_category_translations();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('service_category_translations');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION guard_service_category_translations()');
        }
    }
};
