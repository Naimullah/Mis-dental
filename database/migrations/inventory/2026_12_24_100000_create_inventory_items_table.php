<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table 123: one clinic's stock items. There is no stock balance column: stock comes from posted movements.
 * Also closes two gaps on earlier tables: a unit an item uses keeps its kind and places and stays available
 * (table 122), and a category with current items cannot be archived (table 121).
 */
return new class extends Migration
{
    private const UNIT_USED = 'A measurement unit used by items cannot change or be archived';

    private const CATEGORY_USED = 'A category with items cannot be archived';

    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'pgsql'], true)) {
            throw new RuntimeException('Inventory items require SQLite or PostgreSQL.');
        }
        $sqlite = $driver === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        $sku = $sqlite ? "sku NOT GLOB '*[^A-Z0-9_./-]*' AND length(sku) BETWEEN 1 AND 160" : "sku ~ '^[A-Z0-9_./-]{1,160}$'";
        $timestamp = $sqlite ? 'TIMESTAMP' : 'TIMESTAMPTZ';

        DB::statement(<<<SQL
            CREATE TABLE inventory_items (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                category_id BIGINT NOT NULL,
                sku VARCHAR(160) NOT NULL CHECK ({$sku}),
                name VARCHAR(180) NOT NULL CHECK (length(trim(name)) > 0 AND length(name) <= 180),
                base_unit_code VARCHAR(40) NOT NULL REFERENCES measurement_units (code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                lot_tracking BOOLEAN NOT NULL CHECK (lot_tracking IN (FALSE, TRUE)),
                expiry_tracking BOOLEAN NOT NULL CHECK (expiry_tracking IN (FALSE, TRUE)),
                is_active BOOLEAN NOT NULL DEFAULT TRUE CHECK (is_active IN (FALSE, TRUE)),
                deleted_at {$timestamp},
                CHECK (expiry_tracking = FALSE OR lot_tracking = TRUE),
                UNIQUE (clinic_id, id),
                UNIQUE (clinic_id, sku),
                FOREIGN KEY (clinic_id, category_id) REFERENCES inventory_categories (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX inventory_items_category ON inventory_items (clinic_id, category_id)');
        DB::statement('CREATE INDEX inventory_items_unit ON inventory_items (base_unit_code)');

        $unitUsed = self::UNIT_USED;
        $categoryUsed = self::CATEGORY_USED;

        if ($sqlite) {
            DB::unprepared("CREATE TRIGGER inventory_items_identity BEFORE UPDATE ON inventory_items
                WHEN NEW.id IS NOT OLD.id OR NEW.clinic_id IS NOT OLD.clinic_id OR NEW.sku IS NOT OLD.sku
                BEGIN SELECT RAISE(ABORT, 'An inventory item keeps its clinic and SKU'); END");
            DB::unprepared("CREATE TRIGGER inventory_items_no_delete BEFORE DELETE ON inventory_items
                BEGIN SELECT RAISE(ABORT, 'Inventory items are archived, not deleted'); END");
            foreach (['insert' => 'INSERT', 'update' => 'UPDATE OF category_id, base_unit_code'] as $suffix => $event) {
                $changed = $suffix === 'update' ? '(NEW.category_id IS NOT OLD.category_id OR NEW.base_unit_code IS NOT OLD.base_unit_code) AND ' : '';
                DB::unprepared("CREATE TRIGGER inventory_items_available_{$suffix} BEFORE {$event} ON inventory_items
                    WHEN {$changed}(EXISTS (SELECT 1 FROM inventory_categories WHERE id = NEW.category_id AND deleted_at IS NOT NULL)
                        OR EXISTS (SELECT 1 FROM measurement_units WHERE code = NEW.base_unit_code AND deleted_at IS NOT NULL))
                    BEGIN SELECT RAISE(ABORT, 'An item needs a category and unit that are not archived'); END");
            }
            DB::unprepared("CREATE TRIGGER measurement_units_in_use BEFORE UPDATE ON measurement_units
                WHEN (NEW.dimension IS NOT OLD.dimension OR NEW.\"precision\" IS NOT OLD.\"precision\" OR (OLD.deleted_at IS NULL AND NEW.deleted_at IS NOT NULL))
                    AND EXISTS (SELECT 1 FROM inventory_items WHERE base_unit_code = OLD.code)
                BEGIN SELECT RAISE(ABORT, '{$unitUsed}'); END");
            DB::unprepared("CREATE TRIGGER inventory_categories_in_use BEFORE UPDATE OF deleted_at ON inventory_categories
                WHEN OLD.deleted_at IS NULL AND NEW.deleted_at IS NOT NULL
                    AND EXISTS (SELECT 1 FROM inventory_items WHERE category_id = OLD.id AND deleted_at IS NULL)
                BEGIN SELECT RAISE(ABORT, '{$categoryUsed}'); END");

            return;
        }

        DB::unprepared("CREATE FUNCTION guard_inventory_items() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Inventory items are archived, not deleted' USING ERRCODE = '23514';
                END IF;
                IF TG_OP = 'UPDATE' AND (NEW.id, NEW.clinic_id, NEW.sku) IS DISTINCT FROM (OLD.id, OLD.clinic_id, OLD.sku) THEN
                    RAISE EXCEPTION 'An inventory item keeps its clinic and SKU' USING ERRCODE = '23514';
                END IF;
                IF (TG_OP = 'INSERT' OR (NEW.category_id, NEW.base_unit_code) IS DISTINCT FROM (OLD.category_id, OLD.base_unit_code))
                    AND (EXISTS (SELECT 1 FROM inventory_categories WHERE id = NEW.category_id AND deleted_at IS NOT NULL)
                        OR EXISTS (SELECT 1 FROM measurement_units WHERE code = NEW.base_unit_code AND deleted_at IS NOT NULL)) THEN
                    RAISE EXCEPTION 'An item needs a category and unit that are not archived' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER inventory_items_guard BEFORE INSERT OR UPDATE OR DELETE ON inventory_items
                FOR EACH ROW EXECUTE FUNCTION guard_inventory_items();
            CREATE FUNCTION guard_unit_in_use() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF (NEW.dimension IS DISTINCT FROM OLD.dimension OR NEW.\"precision\" IS DISTINCT FROM OLD.\"precision\" OR (OLD.deleted_at IS NULL AND NEW.deleted_at IS NOT NULL))
                    AND EXISTS (SELECT 1 FROM inventory_items WHERE base_unit_code = OLD.code) THEN
                    RAISE EXCEPTION '{$unitUsed}' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER measurement_units_in_use BEFORE UPDATE ON measurement_units
                FOR EACH ROW EXECUTE FUNCTION guard_unit_in_use();
            CREATE FUNCTION guard_category_in_use() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF OLD.deleted_at IS NULL AND NEW.deleted_at IS NOT NULL
                    AND EXISTS (SELECT 1 FROM inventory_items WHERE category_id = OLD.id AND deleted_at IS NULL) THEN
                    RAISE EXCEPTION '{$categoryUsed}' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER inventory_categories_in_use BEFORE UPDATE ON inventory_categories
                FOR EACH ROW EXECUTE FUNCTION guard_category_in_use();");
    }

    public function down(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        DB::unprepared('DROP TRIGGER IF EXISTS measurement_units_in_use'.($sqlite ? '' : ' ON measurement_units'));
        DB::unprepared('DROP TRIGGER IF EXISTS inventory_categories_in_use'.($sqlite ? '' : ' ON inventory_categories'));
        Schema::dropIfExists('inventory_items');

        if (! $sqlite) {
            foreach (['guard_inventory_items', 'guard_unit_in_use', 'guard_category_in_use'] as $function) {
                DB::statement("DROP FUNCTION IF EXISTS {$function}()");
            }
        }
    }
};
