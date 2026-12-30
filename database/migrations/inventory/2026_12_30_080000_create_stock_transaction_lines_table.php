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
        $numeric = $sqlite ? "CHECK (typeof(quantity_delta_base) IN ('integer','real') AND typeof(unit_cost_snapshot) IN ('integer','real'))," : '';
        DB::statement(<<<SQL
            CREATE TABLE stock_transaction_lines (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                transaction_id BIGINT NOT NULL,
                item_id BIGINT NOT NULL,
                lot_id BIGINT,
                stock_location_id BIGINT NOT NULL,
                quantity_delta_base NUMERIC(18,4) NOT NULL CHECK (quantity_delta_base <> 0
                    AND abs(quantity_delta_base) < 100000000000000 AND round(quantity_delta_base,4) = quantity_delta_base),
                unit_cost_snapshot NUMERIC(19,4) NOT NULL CHECK (unit_cost_snapshot >= 0
                    AND unit_cost_snapshot < 1000000000000000 AND round(unit_cost_snapshot,4) = unit_cost_snapshot),
                {$numeric}
                FOREIGN KEY (clinic_id, transaction_id) REFERENCES stock_transactions(clinic_id,id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, item_id) REFERENCES inventory_items(clinic_id,id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, lot_id) REFERENCES inventory_lots(clinic_id,id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, stock_location_id) REFERENCES stock_locations(clinic_id,id) ON DELETE RESTRICT
            )
            SQL);
        foreach (['clinic_id', 'transaction_id', 'item_id', 'lot_id', 'stock_location_id'] as $column) {
            DB::statement("CREATE INDEX stock_lines_{$column} ON stock_transaction_lines ({$column})");
        }
        DB::statement('CREATE INDEX stock_lines_balance ON stock_transaction_lines (clinic_id,stock_location_id,item_id,lot_id)');

        if ($sqlite) {
            foreach (['INSERT', 'UPDATE'] as $event) {
                DB::statement("DROP TRIGGER stock_transactions_guard_{$event}");
            }
        } else {
            DB::statement('DROP TRIGGER stock_transactions_guard ON stock_transactions');
        }
        foreach ($this->guards() as $name => [$table,$event,$invalid,$lock]) {
            if ($sqlite) {
                DB::statement("CREATE TRIGGER {$name} BEFORE {$event} ON {$table}
                    WHEN {$invalid} BEGIN SELECT RAISE(ABORT,'{$name}'); END");
            } else {
                DB::statement("CREATE FUNCTION {$name}() RETURNS trigger LANGUAGE plpgsql AS \$\$
                    BEGIN
                        {$lock}
                        IF {$invalid} THEN RAISE EXCEPTION '{$name}' USING ERRCODE = '23514'; END IF;
                        RETURN NEW;
                    END; \$\$");
                DB::statement("CREATE TRIGGER {$name} BEFORE {$event} ON {$table} FOR EACH ROW EXECUTE FUNCTION {$name}()");
            }
        }
    }

    /** @return array<string,array{string,string,string,string}> */
    private function guards(): array
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $valid = "SELECT 1 FROM stock_transactions t
            JOIN stock_locations s ON s.clinic_id=t.clinic_id AND s.branch_id=t.branch_id
            JOIN inventory_items i ON i.clinic_id=t.clinic_id AND i.id=NEW.item_id
            JOIN measurement_units u ON u.code=i.base_unit_code
            WHERE t.clinic_id=NEW.clinic_id AND t.id=NEW.transaction_id AND t.posted_at IS NULL
              AND s.id=NEW.stock_location_id AND s.status='active' AND s.deleted_at IS NULL
              AND i.is_active AND i.deleted_at IS NULL AND u.deleted_at IS NULL
              AND round(NEW.quantity_delta_base,u.\"precision\")=NEW.quantity_delta_base
              AND ((NOT i.lot_tracking AND NEW.lot_id IS NULL) OR (i.lot_tracking AND EXISTS (
                SELECT 1 FROM inventory_lots l JOIN inventory_lot_locations a ON a.clinic_id=l.clinic_id AND a.lot_id=l.id
                WHERE l.clinic_id=t.clinic_id AND l.id=NEW.lot_id AND l.item_id=i.id AND l.deleted_at IS NULL
                  AND a.stock_location_id=s.id)))";
        $parentLock = 'PERFORM id FROM stock_transactions WHERE clinic_id=NEW.clinic_id AND id=NEW.transaction_id FOR UPDATE;';
        $itemLocks = "IF NEW.posted_at IS NOT NULL THEN
            IF current_setting('transaction_isolation') <> 'read committed' THEN
                RAISE EXCEPTION 'Stock posting requires READ COMMITTED';
            END IF;
            PERFORM i.id FROM inventory_items i WHERE i.clinic_id=NEW.clinic_id AND i.id IN
                (SELECT item_id FROM stock_transaction_lines WHERE clinic_id=NEW.clinic_id AND transaction_id=NEW.id)
                ORDER BY i.id FOR UPDATE;
            END IF;";
        $replace = $sqlite ? ' OR EXISTS (SELECT 1 FROM stock_transaction_lines WHERE id=NEW.id)' : '';
        $insert = "NEW.posted_at IS NOT NULL OR NEW.transaction_type IN ('transfer_out','transfer_in')
            OR (NEW.reversal_of_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM stock_transactions x
                WHERE x.clinic_id=NEW.clinic_id AND x.branch_id=NEW.branch_id AND x.id=NEW.reversal_of_id
                AND x.posted_at IS NOT NULL AND x.reversal_of_id IS NULL))
            OR (NEW.goods_receipt_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM goods_receipts r
                WHERE r.id=NEW.goods_receipt_id AND r.clinic_id=NEW.clinic_id AND r.branch_id=NEW.branch_id AND r.status='draft'))
            OR (NEW.treatment_usage_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM treatment_material_usages m
                JOIN treatment_sessions s ON s.clinic_id=m.clinic_id AND s.id=m.session_id
                WHERE m.id=NEW.treatment_usage_id AND m.clinic_id=NEW.clinic_id AND s.branch_id=NEW.branch_id AND m.status='draft'))";
        $identity = 'OLD.posted_at IS NOT NULL OR NEW.clinic_id<>OLD.clinic_id OR NEW.id<>OLD.id
            OR NEW.branch_id<>OLD.branch_id OR NEW.transaction_type<>OLD.transaction_type
            OR NEW.goods_receipt_id IS DISTINCT FROM OLD.goods_receipt_id
            OR NEW.transfer_id IS DISTINCT FROM OLD.transfer_id
            OR NEW.treatment_usage_id IS DISTINCT FROM OLD.treatment_usage_id
            OR NEW.reversal_of_id IS DISTINCT FROM OLD.reversal_of_id
            OR (NEW.transaction_no<>OLD.transaction_no AND (OLD.transaction_type<>\'adjustment\' OR NEW.posted_at IS NOT NULL))';
        $lines = 'd.clinic_id=NEW.clinic_id AND d.transaction_id=NEW.id';
        $sum = $sqlite ? 'SUM(CAST(round(d.quantity_delta_base*10000) AS INTEGER))' : 'SUM(d.quantity_delta_base)';
        $invalid = "NOT EXISTS (SELECT 1 FROM stock_transaction_lines d WHERE {$lines})
            OR NOT EXISTS (SELECT 1 FROM audit_logs a WHERE a.clinic_id=NEW.clinic_id AND a.actor_id=NEW.posted_by
                AND a.entity_type='stock_transaction' AND a.entity_id=CAST(NEW.id AS TEXT) AND a.action='stock_transaction.posted')
            OR EXISTS (SELECT 1 FROM stock_transaction_lines d
                JOIN stock_transactions h ON h.clinic_id=d.clinic_id AND h.id=d.transaction_id
                WHERE d.clinic_id=NEW.clinic_id AND (h.id=NEW.id OR h.posted_at IS NOT NULL)
                AND d.item_id IN (SELECT item_id FROM stock_transaction_lines WHERE clinic_id=NEW.clinic_id AND transaction_id=NEW.id)
                GROUP BY d.item_id,d.stock_location_id,d.lot_id HAVING {$sum}<0)
            OR (NEW.transaction_type<>'adjustment' AND EXISTS (
                SELECT 1 FROM (
                    SELECT d.item_id,d.stock_location_id,d.lot_id,d.quantity_delta_base AS qty,d.unit_cost_snapshot,1 AS n
                    FROM stock_transaction_lines d WHERE {$lines}
                    UNION ALL
                    SELECT item_id,stock_location_id,lot_id,-quantity_delta_base,unit_cost_snapshot,-1 FROM stock_transaction_lines
                      WHERE clinic_id=NEW.clinic_id AND transaction_id=NEW.reversal_of_id
                    UNION ALL
                    SELECT item_id,stock_location_id,lot_id,quantity_base,unit_cost_snapshot,-1 FROM goods_receipt_items
                      WHERE clinic_id=NEW.clinic_id AND goods_receipt_id=NEW.goods_receipt_id
                    UNION ALL
                    SELECT item_id,stock_location_id,lot_id,-quantity_base,unit_cost_snapshot,-1 FROM treatment_material_usages
                      WHERE clinic_id=NEW.clinic_id AND id=NEW.treatment_usage_id
                ) expected GROUP BY item_id,stock_location_id,lot_id,qty,unit_cost_snapshot HAVING SUM(n)<>0))";

        $rules = [
            'stock_line_insert' => ['stock_transaction_lines', 'INSERT', "NOT EXISTS ({$valid}){$replace}", $parentLock],
            'stock_line_edit' => ['stock_transaction_lines', 'UPDATE', "NEW.id<>OLD.id OR NEW.clinic_id<>OLD.clinic_id
                OR NEW.transaction_id<>OLD.transaction_id OR NOT EXISTS ({$valid} AND t.transaction_type='adjustment')", $parentLock],
            'stock_line_delete' => ['stock_transaction_lines', 'DELETE', 'TRUE', ''],
            'stock_line_unit' => ['inventory_items', 'UPDATE', '(NEW.base_unit_code<>OLD.base_unit_code OR NEW.lot_tracking<>OLD.lot_tracking)
                AND EXISTS (SELECT 1 FROM stock_transaction_lines d WHERE d.clinic_id=OLD.clinic_id AND d.item_id=OLD.id)', ''],
            'stock_header_insert' => ['stock_transactions', 'INSERT', $insert, ''],
            'stock_header_edit' => ['stock_transactions', 'UPDATE', "{$identity} OR (NEW.posted_at IS NOT NULL AND ({$invalid}))", $itemLocks],
        ];
        if (! $sqlite) {
            $rules['stock_header_delete'] = ['stock_transactions', 'DELETE', 'TRUE', ''];
        }

        return $rules;
    }

    public function down(): void
    {
        if (DB::table('stock_transaction_lines')->exists()) {
            throw new RuntimeException('Cannot remove recorded stock history.');
        }
        $sqlite = DB::getDriverName() === 'sqlite';
        foreach ($this->guards() as $name => [$table]) {
            if ($sqlite) {
                DB::statement("DROP TRIGGER {$name}");
            } else {
                DB::statement("DROP TRIGGER {$name} ON {$table}");
                DB::statement("DROP FUNCTION {$name}()");
            }
        }
        Schema::dropIfExists('stock_transaction_lines');
        if ($sqlite) {
            $blocked = "NEW.transaction_type <> 'adjustment' OR NEW.posted_at IS NOT NULL OR NEW.posted_by IS NOT NULL";
            $fixed = 'OLD.posted_at IS NOT NULL OR NEW.id<>OLD.id OR NEW.clinic_id<>OLD.clinic_id
                OR NEW.branch_id<>OLD.branch_id OR NEW.transaction_type<>OLD.transaction_type';
            foreach (['INSERT' => $blocked, 'UPDATE' => "$blocked OR $fixed"] as $event => $condition) {
                DB::statement("CREATE TRIGGER stock_transactions_guard_{$event} BEFORE {$event} ON stock_transactions
                    WHEN {$condition} BEGIN SELECT RAISE(ABORT, 'Protected stock transaction'); END");
            }
        } else {
            DB::statement('CREATE TRIGGER stock_transactions_guard BEFORE INSERT OR UPDATE OR DELETE ON stock_transactions
                FOR EACH ROW EXECUTE FUNCTION guard_stock_transaction()');
        }
    }
};
