<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table 128: an inventory category's name per language. One row per category and language; a cleared name is
 * marked removed and typing it again restores the row. The clinic must own the category.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'pgsql'], true)) {
            throw new RuntimeException('Inventory category translations require SQLite or PostgreSQL.');
        }
        $timestamp = $driver === 'sqlite' ? 'TIMESTAMP' : 'TIMESTAMPTZ';

        DB::statement(<<<SQL
            CREATE TABLE inventory_category_translations (
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                category_id BIGINT NOT NULL,
                locale_code VARCHAR(20) NOT NULL REFERENCES locales (code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                display_name VARCHAR(160) NOT NULL CHECK (length(trim(display_name)) > 0 AND length(display_name) <= 160),
                deleted_at {$timestamp},
                PRIMARY KEY (category_id, locale_code),
                FOREIGN KEY (clinic_id, category_id) REFERENCES inventory_categories (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX inventory_category_translations_clinic ON inventory_category_translations (clinic_id, category_id)');
        DB::statement('CREATE INDEX inventory_category_translations_locale ON inventory_category_translations (locale_code)');

        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER inventory_category_translations_identity BEFORE UPDATE ON inventory_category_translations
                WHEN NEW.clinic_id IS NOT OLD.clinic_id OR NEW.category_id IS NOT OLD.category_id OR NEW.locale_code IS NOT OLD.locale_code
                BEGIN SELECT RAISE(ABORT, 'A translation keeps its clinic, category and language'); END");
            DB::unprepared("CREATE TRIGGER inventory_category_translations_no_delete BEFORE DELETE ON inventory_category_translations
                BEGIN SELECT RAISE(ABORT, 'Translations are marked removed, not deleted'); END");

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION guard_inventory_category_translations() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Translations are marked removed, not deleted' USING ERRCODE = '23514';
                END IF;
                IF (NEW.clinic_id, NEW.category_id, NEW.locale_code) IS DISTINCT FROM (OLD.clinic_id, OLD.category_id, OLD.locale_code) THEN
                    RAISE EXCEPTION 'A translation keeps its clinic, category and language' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER inventory_category_translations_guard BEFORE UPDATE OR DELETE ON inventory_category_translations
                FOR EACH ROW EXECUTE FUNCTION guard_inventory_category_translations();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_category_translations');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS guard_inventory_category_translations()');
        }
    }
};
