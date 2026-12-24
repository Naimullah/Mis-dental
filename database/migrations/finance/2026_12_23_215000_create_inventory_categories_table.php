<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        $deletedAt = $sqlite ? 'TIMESTAMP' : 'TIMESTAMPTZ';
        $codeCheck = 'length(trim(code)) BETWEEN 1 AND 40 AND code = upper(code)';

        DB::statement(<<<SQL
            CREATE TABLE inventory_categories (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                code VARCHAR(40) NOT NULL CHECK ({$codeCheck}),
                name VARCHAR(180) NOT NULL CHECK (length(trim(name)) > 0 AND length(name) <= 180),
                is_active BOOLEAN NOT NULL DEFAULT TRUE CHECK (is_active IN (FALSE, TRUE)),
                deleted_at {$deletedAt} NULL,
                UNIQUE (clinic_id, id)
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX inventory_categories_clinic_code_unique ON inventory_categories (clinic_id, code)');

        if ($sqlite) {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER inventory_categories_identity BEFORE UPDATE ON inventory_categories
                WHEN NEW.id IS NOT OLD.id OR NEW.clinic_id IS NOT OLD.clinic_id
                BEGIN
                    SELECT RAISE(ABORT, 'Inventory categories cannot move between clinics or change identity');
                END;
                CREATE TRIGGER inventory_categories_no_delete BEFORE DELETE ON inventory_categories
                BEGIN
                    SELECT RAISE(ABORT, 'Inventory categories are archived, not deleted');
                END;
                SQL);

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION guard_inventory_categories() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Inventory categories are archived, not deleted' USING ERRCODE = '23514';
                END IF;
                IF NEW.id IS DISTINCT FROM OLD.id OR NEW.clinic_id IS DISTINCT FROM OLD.clinic_id THEN
                    RAISE EXCEPTION 'Inventory categories cannot move between clinics or change identity' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER inventory_categories_guard BEFORE UPDATE OR DELETE ON inventory_categories
                FOR EACH ROW EXECUTE FUNCTION guard_inventory_categories();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_categories');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS guard_inventory_categories()');
        }
    }
};
