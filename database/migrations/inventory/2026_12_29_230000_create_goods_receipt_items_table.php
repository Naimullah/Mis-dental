<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        $types = $sqlite ? "CHECK (typeof(quantity_base) IN ('integer','real') AND typeof(unit_cost_snapshot) IN ('integer','real'))," : '';
        DB::statement(<<<SQL
            CREATE TABLE goods_receipt_items (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                goods_receipt_id BIGINT NOT NULL,
                purchase_order_item_id BIGINT NOT NULL,
                item_id BIGINT NOT NULL,
                lot_id BIGINT,
                stock_location_id BIGINT NOT NULL,
                quantity_base NUMERIC(18,4) NOT NULL CHECK (quantity_base > 0 AND quantity_base < 100000000000000 AND round(quantity_base, 4) = quantity_base),
                unit_cost_snapshot NUMERIC(19,4) NOT NULL CHECK (unit_cost_snapshot >= 0 AND unit_cost_snapshot < 1000000000000000 AND round(unit_cost_snapshot, 4) = unit_cost_snapshot),
                {$types}
                UNIQUE (clinic_id, id),
                FOREIGN KEY (clinic_id, goods_receipt_id) REFERENCES goods_receipts(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, purchase_order_item_id) REFERENCES purchase_order_items(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, item_id) REFERENCES inventory_items(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, lot_id) REFERENCES inventory_lots(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, stock_location_id) REFERENCES stock_locations(clinic_id, id) ON DELETE RESTRICT
            )
            SQL);
        foreach (['clinic_id', 'goods_receipt_id', 'purchase_order_item_id', 'item_id', 'lot_id', 'stock_location_id'] as $column) {
            DB::statement("CREATE INDEX goods_receipt_items_{$column} ON goods_receipt_items ({$column})");
        }
        if ($sqlite) {
            // SQLite REPLACE can delete a conflicting row without firing the deletion guard.
            DB::statement("CREATE TRIGGER goods_receipt_items_no_replace BEFORE INSERT ON goods_receipt_items
                WHEN EXISTS (SELECT 1 FROM goods_receipt_items WHERE id = NEW.id)
                BEGIN SELECT RAISE(ABORT, 'goods_receipt_items_no_replace'); END");
        }
        foreach ($this->guards() as $name => [$table, $event, $condition]) {
            if ($sqlite) {
                DB::statement("CREATE TRIGGER {$name} BEFORE {$event} ON {$table}
                    WHEN {$condition} BEGIN SELECT RAISE(ABORT, '{$name}'); END");
            } else {
                $row = $event === 'DELETE' ? 'OLD' : 'NEW';
                DB::statement("CREATE FUNCTION {$name}() RETURNS trigger LANGUAGE plpgsql AS \$\$
                    BEGIN
                        IF {$condition} THEN RAISE EXCEPTION '{$name}' USING ERRCODE = '23514'; END IF;
                        RETURN {$row};
                    END; \$\$");
                DB::statement("CREATE TRIGGER {$name} BEFORE {$event} ON {$table} FOR EACH ROW EXECUTE FUNCTION {$name}()");
            }
        }
    }

    /** @return array<string,array{string,string,string}> */
    private function guards(): array
    {
        // Expiry depends on the branch time zone, so the service checks it.
        $invalid = "NOT EXISTS (
                SELECT 1 FROM goods_receipts r
                JOIN purchase_order_items l ON l.clinic_id = r.clinic_id AND l.purchase_order_id = r.purchase_order_id
                JOIN inventory_items i ON i.clinic_id = l.clinic_id AND i.id = l.item_id
                JOIN measurement_units u ON u.code = i.base_unit_code
                JOIN stock_locations s ON s.clinic_id = r.clinic_id AND s.branch_id = r.branch_id
                WHERE r.clinic_id = NEW.clinic_id AND r.id = NEW.goods_receipt_id AND r.status = 'draft'
                    AND l.id = NEW.purchase_order_item_id AND l.deleted_at IS NULL
                    AND l.item_id = NEW.item_id AND l.unit_cost_snapshot = NEW.unit_cost_snapshot
                    AND round(NEW.quantity_base, u.\"precision\") = NEW.quantity_base
                    AND s.id = NEW.stock_location_id AND s.status = 'active' AND s.deleted_at IS NULL
                    AND ((i.lot_tracking AND NEW.lot_id IS NOT NULL AND EXISTS (SELECT 1 FROM inventory_lots t
                            WHERE t.clinic_id = r.clinic_id AND t.id = NEW.lot_id AND t.item_id = l.item_id AND t.deleted_at IS NULL))
                        OR (NOT i.lot_tracking AND NEW.lot_id IS NULL))
                    AND round(NEW.quantity_base + COALESCE((SELECT SUM(o.quantity_base) FROM goods_receipt_items o
                        WHERE o.clinic_id = r.clinic_id AND o.goods_receipt_id = r.id
                            AND o.purchase_order_item_id = l.id AND o.id <> COALESCE(NEW.id, -1)), 0), 4) <= l.quantity)";
        $draft = "EXISTS (SELECT 1 FROM goods_receipts r WHERE r.clinic_id = OLD.clinic_id
            AND r.id = OLD.goods_receipt_id AND r.status = 'draft')";

        return [
            'goods_receipt_items_start' => ['goods_receipt_items', 'INSERT', $invalid],
            'goods_receipt_items_edit' => ['goods_receipt_items', 'UPDATE', "{$invalid}
                OR NEW.id <> OLD.id OR NEW.clinic_id <> OLD.clinic_id OR NEW.goods_receipt_id <> OLD.goods_receipt_id
                OR NEW.purchase_order_item_id <> OLD.purchase_order_item_id OR NEW.item_id <> OLD.item_id"],
            'goods_receipt_items_remove' => ['goods_receipt_items', 'DELETE', "NOT {$draft}"],
            'goods_receipt_items_keep_location' => ['stock_locations', 'UPDATE', "(NEW.status <> 'active' OR NEW.deleted_at IS NOT NULL)
                AND EXISTS (SELECT 1 FROM goods_receipt_items g
                    JOIN goods_receipts r ON r.clinic_id = g.clinic_id AND r.id = g.goods_receipt_id
                    WHERE g.clinic_id = OLD.clinic_id AND g.stock_location_id = OLD.id AND r.status = 'draft')"],
        ];
    }

    public function down(): void
    {
        foreach ($this->guards() as $name => [$table]) {
            if (DB::getDriverName() === 'sqlite') {
                DB::statement("DROP TRIGGER {$name}");
            } else {
                DB::statement("DROP TRIGGER {$name} ON {$table}");
                DB::statement("DROP FUNCTION {$name}()");
            }
        }
        Schema::dropIfExists('goods_receipt_items');
    }
};
