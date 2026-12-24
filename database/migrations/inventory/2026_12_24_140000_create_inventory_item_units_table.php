<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table 124: the other units (and barcodes) of one item. base_units_per_unit is how many of the item's base unit
 * make one of this unit. Rows of one item and unit always hold the same quantity. Also closes two gaps on earlier
 * tables: an item with unit rows keeps its base unit (table 123), and a unit used by a row cannot be archived
 * (table 122). Archived rows count.
 */
return new class extends Migration
{
    private const BASE_KEPT = 'An item with units keeps its base unit';

    private const UNIT_USED = 'A measurement unit used by item units cannot be archived';

    private const PARENTS = 'An item unit needs an item and unit that are not archived';

    private const RATIO = 'The item unit quantity does not agree with the item';

    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'pgsql'], true)) {
            throw new RuntimeException('Inventory item units require SQLite or PostgreSQL.');
        }
        $sqlite = $driver === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        $barcode = $sqlite
            ? "length(barcode) BETWEEN 1 AND 160 AND instr(barcode, ' ') = 0 AND instr(barcode, char(9)) = 0 AND instr(barcode, char(10)) = 0 AND instr(barcode, char(13)) = 0"
            : "barcode ~ '^[^[:space:]]{1,160}$'";
        $timestamp = $sqlite ? 'TIMESTAMP' : 'TIMESTAMPTZ';

        DB::statement(<<<SQL
            CREATE TABLE inventory_item_units (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                item_id BIGINT NOT NULL,
                unit_code VARCHAR(40) NOT NULL REFERENCES measurement_units (code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                base_units_per_unit NUMERIC(14,4) NOT NULL CHECK (
                    base_units_per_unit > 0 AND base_units_per_unit <= 9999999999.9999
                    AND round(base_units_per_unit, 4) = base_units_per_unit
                ),
                barcode VARCHAR(160) CHECK ({$barcode}),
                deleted_at {$timestamp},
                UNIQUE (clinic_id, barcode),
                FOREIGN KEY (clinic_id, item_id) REFERENCES inventory_items (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX inventory_item_units_item ON inventory_item_units (clinic_id, item_id)');
        DB::statement('CREATE INDEX inventory_item_units_unit ON inventory_item_units (unit_code)');
        DB::statement('CREATE UNIQUE INDEX inventory_item_units_plain ON inventory_item_units (clinic_id, item_id, unit_code) WHERE barcode IS NULL');

        $baseKept = self::BASE_KEPT;
        $unitUsed = self::UNIT_USED;
        $parents = self::PARENTS;
        $ratio = self::RATIO;
        $siblings = 'clinic_id = NEW.clinic_id AND item_id = NEW.item_id AND unit_code = NEW.unit_code';
        $archivedParent = 'EXISTS (SELECT 1 FROM inventory_items WHERE id = NEW.item_id AND deleted_at IS NOT NULL)
            OR EXISTS (SELECT 1 FROM measurement_units WHERE code = NEW.unit_code AND deleted_at IS NOT NULL)';
        $notOne = 'NEW.base_units_per_unit <> 1
            AND EXISTS (SELECT 1 FROM inventory_items WHERE id = NEW.item_id AND base_unit_code = NEW.unit_code)';
        $otherQuantity = "EXISTS (SELECT 1 FROM inventory_item_units WHERE {$siblings} AND base_units_per_unit <> NEW.base_units_per_unit)";
        $spread = "UPDATE inventory_item_units SET base_units_per_unit = NEW.base_units_per_unit
            WHERE {$siblings} AND base_units_per_unit <> NEW.base_units_per_unit";

        if ($sqlite) {
            DB::unprepared("CREATE TRIGGER inventory_item_units_identity BEFORE UPDATE ON inventory_item_units
                WHEN NEW.id IS NOT OLD.id OR NEW.clinic_id IS NOT OLD.clinic_id OR NEW.item_id IS NOT OLD.item_id OR NEW.unit_code IS NOT OLD.unit_code
                BEGIN SELECT RAISE(ABORT, 'An item unit keeps its item and unit'); END");
            DB::unprepared("CREATE TRIGGER inventory_item_units_no_delete BEFORE DELETE ON inventory_item_units
                BEGIN SELECT RAISE(ABORT, 'Item units are archived, not deleted'); END");
            DB::unprepared("CREATE TRIGGER inventory_item_units_insert BEFORE INSERT ON inventory_item_units
                BEGIN
                    SELECT RAISE(ABORT, '{$parents}') WHERE {$archivedParent};
                    SELECT RAISE(ABORT, '{$ratio}') WHERE ({$notOne}) OR {$otherQuantity};
                END");
            DB::unprepared("CREATE TRIGGER inventory_item_units_update BEFORE UPDATE ON inventory_item_units
                WHEN NEW.base_units_per_unit IS NOT OLD.base_units_per_unit OR NEW.barcode IS NOT OLD.barcode
                    OR (OLD.deleted_at IS NOT NULL AND NEW.deleted_at IS NULL)
                BEGIN
                    SELECT RAISE(ABORT, '{$parents}') WHERE {$archivedParent};
                    SELECT RAISE(ABORT, '{$ratio}') WHERE {$notOne};
                END");
            DB::unprepared("CREATE TRIGGER inventory_item_units_spread AFTER UPDATE OF base_units_per_unit ON inventory_item_units
                BEGIN {$spread}; END");
            DB::unprepared("CREATE TRIGGER inventory_items_base_kept BEFORE UPDATE OF base_unit_code ON inventory_items
                WHEN NEW.base_unit_code IS NOT OLD.base_unit_code AND EXISTS (SELECT 1 FROM inventory_item_units WHERE item_id = OLD.id)
                BEGIN SELECT RAISE(ABORT, '{$baseKept}'); END");
            DB::unprepared("CREATE TRIGGER measurement_units_item_units BEFORE UPDATE OF deleted_at ON measurement_units
                WHEN OLD.deleted_at IS NULL AND NEW.deleted_at IS NOT NULL
                    AND EXISTS (SELECT 1 FROM inventory_item_units WHERE unit_code = OLD.code)
                BEGIN SELECT RAISE(ABORT, '{$unitUsed}'); END");

            return;
        }

        DB::unprepared("CREATE FUNCTION guard_inventory_item_units() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Item units are archived, not deleted' USING ERRCODE = '23514';
                END IF;
                IF TG_OP = 'UPDATE' THEN
                    IF (NEW.id, NEW.clinic_id, NEW.item_id, NEW.unit_code) IS DISTINCT FROM (OLD.id, OLD.clinic_id, OLD.item_id, OLD.unit_code) THEN
                        RAISE EXCEPTION 'An item unit keeps its item and unit' USING ERRCODE = '23514';
                    END IF;
                    IF NEW.base_units_per_unit IS NOT DISTINCT FROM OLD.base_units_per_unit AND NEW.barcode IS NOT DISTINCT FROM OLD.barcode
                        AND NOT (OLD.deleted_at IS NOT NULL AND NEW.deleted_at IS NULL) THEN
                        RETURN NEW;
                    END IF;
                END IF;
                IF {$archivedParent} THEN
                    RAISE EXCEPTION '{$parents}' USING ERRCODE = '23514';
                END IF;
                IF ({$notOne}) OR (TG_OP = 'INSERT' AND {$otherQuantity}) THEN
                    RAISE EXCEPTION '{$ratio}' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER inventory_item_units_guard BEFORE INSERT OR UPDATE OR DELETE ON inventory_item_units
                FOR EACH ROW EXECUTE FUNCTION guard_inventory_item_units();
            CREATE FUNCTION spread_item_unit_quantity() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                {$spread};
                RETURN NULL;
            END;
            \$\$;
            CREATE TRIGGER inventory_item_units_spread AFTER UPDATE OF base_units_per_unit ON inventory_item_units
                FOR EACH ROW EXECUTE FUNCTION spread_item_unit_quantity();
            CREATE FUNCTION guard_item_base_unit() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF NEW.base_unit_code IS DISTINCT FROM OLD.base_unit_code
                    AND EXISTS (SELECT 1 FROM inventory_item_units WHERE item_id = OLD.id) THEN
                    RAISE EXCEPTION '{$baseKept}' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER inventory_items_base_kept BEFORE UPDATE ON inventory_items
                FOR EACH ROW EXECUTE FUNCTION guard_item_base_unit();
            CREATE FUNCTION guard_unit_in_item_units() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF OLD.deleted_at IS NULL AND NEW.deleted_at IS NOT NULL
                    AND EXISTS (SELECT 1 FROM inventory_item_units WHERE unit_code = OLD.code) THEN
                    RAISE EXCEPTION '{$unitUsed}' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER measurement_units_item_units BEFORE UPDATE ON measurement_units
                FOR EACH ROW EXECUTE FUNCTION guard_unit_in_item_units();");
    }

    public function down(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        DB::unprepared('DROP TRIGGER IF EXISTS inventory_items_base_kept'.($sqlite ? '' : ' ON inventory_items'));
        DB::unprepared('DROP TRIGGER IF EXISTS measurement_units_item_units'.($sqlite ? '' : ' ON measurement_units'));
        Schema::dropIfExists('inventory_item_units');

        if (! $sqlite) {
            foreach (['guard_inventory_item_units', 'spread_item_unit_quantity', 'guard_item_base_unit', 'guard_unit_in_item_units'] as $function) {
                DB::statement("DROP FUNCTION IF EXISTS {$function}()");
            }
        }
    }
};
