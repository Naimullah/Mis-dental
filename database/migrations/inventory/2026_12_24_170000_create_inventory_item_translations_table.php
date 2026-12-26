<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Table 130. Retain one row per item and locale, including archived translations. */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'pgsql'], true)) {
            throw new RuntimeException('Inventory item translations require SQLite or PostgreSQL.');
        }
        $timestamp = $driver === 'sqlite' ? 'TIMESTAMP' : 'TIMESTAMPTZ';

        DB::statement(<<<SQL
            CREATE TABLE inventory_item_translations (
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                item_id BIGINT NOT NULL REFERENCES inventory_items (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                locale_code VARCHAR(20) NOT NULL CHECK (length(locale_code) BETWEEN 1 AND 20) REFERENCES locales (code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                display_name VARCHAR(200) NOT NULL CHECK (length(trim(display_name)) > 0 AND length(display_name) <= 200),
                description TEXT,
                deleted_at {$timestamp},
                PRIMARY KEY (item_id, locale_code),
                FOREIGN KEY (clinic_id, item_id) REFERENCES inventory_items (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX inventory_item_translations_clinic ON inventory_item_translations (clinic_id, item_id)');
        DB::statement('CREATE INDEX inventory_item_translations_locale ON inventory_item_translations (locale_code)');

        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER inventory_item_translations_identity BEFORE UPDATE ON inventory_item_translations
                WHEN NEW.clinic_id IS NOT OLD.clinic_id OR NEW.item_id IS NOT OLD.item_id OR NEW.locale_code IS NOT OLD.locale_code
                BEGIN SELECT RAISE(ABORT, 'A translation keeps its clinic, item and language'); END");
            DB::unprepared("CREATE TRIGGER inventory_item_translations_no_delete BEFORE DELETE ON inventory_item_translations
                BEGIN SELECT RAISE(ABORT, 'Translations are marked removed, not deleted'); END");

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION guard_inventory_item_translations() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Translations are marked removed, not deleted' USING ERRCODE = '23514';
                END IF;
                IF (NEW.clinic_id, NEW.item_id, NEW.locale_code) IS DISTINCT FROM (OLD.clinic_id, OLD.item_id, OLD.locale_code) THEN
                    RAISE EXCEPTION 'A translation keeps its clinic, item and language' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER inventory_item_translations_guard BEFORE UPDATE OR DELETE ON inventory_item_translations
                FOR EACH ROW EXECUTE FUNCTION guard_inventory_item_translations();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_item_translations');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS guard_inventory_item_translations()');
        }
    }
};
