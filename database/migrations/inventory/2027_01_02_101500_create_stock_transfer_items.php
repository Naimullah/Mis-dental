<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Transfer posting requires verified SQLite ledger guards.');
        }
        DB::transaction(function (): void {
            DB::unprepared(<<<'SQL'
                CREATE TABLE stock_transfer_items (
                    id INTEGER PRIMARY KEY AUTOINCREMENT, clinic_id BIGINT NOT NULL,
                    transfer_id BIGINT NOT NULL, item_id BIGINT NOT NULL, lot_id BIGINT,
                    quantity_base NUMERIC(18,4) NOT NULL CHECK (typeof(quantity_base) IN ('integer','real')
                        AND quantity_base>0 AND quantity_base<100000000000000 AND round(quantity_base,4)=quantity_base),
                    unit_cost_snapshot NUMERIC(19,4) NOT NULL CHECK (typeof(unit_cost_snapshot) IN ('integer','real')
                        AND unit_cost_snapshot>=0 AND unit_cost_snapshot<1000000000000000 AND round(unit_cost_snapshot,4)=unit_cost_snapshot),
                    currency_code CHAR(3) NOT NULL REFERENCES currencies(code), minor_units INTEGER NOT NULL,
                    FOREIGN KEY (clinic_id,transfer_id) REFERENCES stock_transfers(clinic_id,id),
                    FOREIGN KEY (clinic_id,item_id) REFERENCES inventory_items(clinic_id,id),
                    FOREIGN KEY (clinic_id,lot_id) REFERENCES inventory_lots(clinic_id,id)
                );
                CREATE UNIQUE INDEX stock_transfer_product ON stock_transfer_items(clinic_id,transfer_id,item_id,coalesce(lot_id,0));
                CREATE INDEX stock_transfer_lot ON stock_transfer_items(clinic_id,lot_id);
                CREATE TRIGGER transfer_item_add BEFORE INSERT ON stock_transfer_items
                WHEN EXISTS (SELECT 1 FROM stock_transfer_items WHERE id=NEW.id) OR NOT EXISTS (
                    SELECT 1 FROM stock_transfers t
                    JOIN inventory_items i ON i.clinic_id=t.clinic_id AND i.id=NEW.item_id
                    JOIN stock_balances b ON b.clinic_id=t.clinic_id AND b.item_id=i.id
                        AND b.stock_location_id=t.from_location_id AND b.lot_id IS NEW.lot_id
                    WHERE t.clinic_id=NEW.clinic_id AND t.id=NEW.transfer_id AND t.status='requested'
                        AND t.deleted_at IS NULL AND i.is_active AND i.deleted_at IS NULL AND b.quantity_base>=NEW.quantity_base)
                BEGIN SELECT RAISE(ABORT,'Invalid transfer item'); END;
                CREATE TRIGGER transfer_item_fixed BEFORE UPDATE ON stock_transfer_items
                BEGIN SELECT RAISE(ABORT,'Transfer items cannot be edited'); END;
                CREATE TRIGGER transfer_item_retain BEFORE DELETE ON stock_transfer_items
                BEGIN SELECT RAISE(ABORT,'Transfer items cannot be deleted'); END;

                DROP TRIGGER stock_transfers_workflow;
                CREATE TRIGGER stock_transfers_workflow BEFORE UPDATE ON stock_transfers
                WHEN (OLD.status='requested' AND OLD.deleted_at IS NOT NULL AND (NEW.deleted_at IS NOT NULL OR NEW.status<>'requested'))
                  OR (NEW.from_location_id<>OLD.from_location_id OR NEW.to_location_id<>OLD.to_location_id)
                    AND (OLD.status<>'requested' OR NEW.status<>'requested' OR OLD.deleted_at IS NOT NULL
                         OR NEW.deleted_at IS NOT NULL OR EXISTS (SELECT 1 FROM stock_transfer_items i WHERE i.transfer_id=OLD.id))
                  OR (OLD.status<>'requested' AND NEW.approved_by IS NOT OLD.approved_by)
                  OR (OLD.shipped_at IS NOT NULL AND OLD.shipped_at IS NOT NEW.shipped_at)
                  OR NOT (
                    (OLD.status='requested' AND NEW.status='requested')
                    OR (OLD.status IN ('requested','approved') AND NEW.status='cancelled' AND OLD.approved_by IS NEW.approved_by)
                    OR (OLD.status='requested' AND NEW.status='approved' AND EXISTS (
                        SELECT 1 FROM stock_transfer_items i WHERE i.clinic_id=OLD.clinic_id AND i.transfer_id=OLD.id))
                    OR (OLD.status='approved' AND NEW.status='shipped' AND EXISTS (
                        SELECT 1 FROM stock_transactions h WHERE h.clinic_id=OLD.clinic_id AND h.transfer_id=OLD.id
                            AND h.transaction_type='transfer_out' AND h.posted_at=NEW.shipped_at))
                    OR (OLD.status='shipped' AND NEW.status='received' AND NEW.received_at>=OLD.shipped_at AND EXISTS (
                        SELECT 1 FROM stock_transactions h WHERE h.clinic_id=OLD.clinic_id AND h.transfer_id=OLD.id
                            AND h.transaction_type='transfer_in' AND h.posted_at=NEW.received_at))
                  )
                BEGIN SELECT RAISE(ABORT,'Invalid stock transfer transition'); END;
                SQL);

            // Extend only the source checks. Keep the existing immutable-header, audit,
            // quantity, reversal and negative-balance guards intact.
            $this->extend('stock_header_insert', "NEW.transaction_type IN ('transfer_out','transfer_in')", <<<'SQL'
                (NEW.transfer_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM stock_transfers t JOIN stock_locations l ON l.clinic_id=t.clinic_id AND l.branch_id=NEW.branch_id
                    WHERE t.clinic_id=NEW.clinic_id AND t.id=NEW.transfer_id AND t.deleted_at IS NULL AND (
                        (NEW.transaction_type='transfer_out' AND t.status='approved' AND l.id=t.from_location_id)
                        OR (NEW.transaction_type='transfer_in' AND t.status='shipped' AND l.id=t.to_location_id))))
                SQL);
            $this->extend('stock_header_edit', 'AND id=NEW.treatment_usage_id', <<<'SQL'
                AND id=NEW.treatment_usage_id
                UNION ALL
                SELECT i.item_id, CASE NEW.transaction_type WHEN 'transfer_in' THEN t.to_location_id ELSE t.from_location_id END,
                    i.lot_id, CASE NEW.transaction_type WHEN 'transfer_in' THEN i.quantity_base ELSE -i.quantity_base END,
                    i.unit_cost_snapshot,-1
                FROM stock_transfer_items i JOIN stock_transfers t ON t.id=i.transfer_id AND t.clinic_id=i.clinic_id
                WHERE i.clinic_id=NEW.clinic_id AND i.transfer_id=NEW.transfer_id AND
                    ((NEW.transaction_type='transfer_out' AND t.status='approved') OR (NEW.transaction_type='transfer_in' AND t.status='shipped'))
                SQL);
        });
    }

    private function extend(string $name, string $part, string $replacement): void
    {
        $definition = DB::table('sqlite_master')->where(['type' => 'trigger', 'name' => $name])->value('sql');
        if (! is_string($definition) || substr_count($definition, $part) !== 1) {
            throw new LogicException('Review the stock guard before extending it: '.$name);
        }
        DB::statement("DROP TRIGGER $name");
        DB::statement(str_replace($part, $replacement, $definition));
    }

    public function down(): void
    {
        throw new LogicException('Preserve stock movements and their transfer lines.');
    }
};
