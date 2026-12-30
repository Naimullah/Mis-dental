<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $stamp = $sqlite ? 'DATETIME' : 'TIMESTAMPTZ';
        $types = $sqlite ? "CHECK (typeof(quantity_base) IN ('integer','real')
            AND strftime('%Y-%m-%d %H:%M:%S', updated_at, '+0 days') IS updated_at)," : '';
        DB::statement(<<<SQL
            CREATE TABLE stock_balances (
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                stock_location_id BIGINT NOT NULL,
                item_id BIGINT NOT NULL,
                lot_id BIGINT,
                quantity_base NUMERIC(18,4) NOT NULL CHECK (quantity_base >= 0
                    AND quantity_base < 100000000000000 AND round(quantity_base,4) = quantity_base),
                updated_at {$stamp} NOT NULL,
                {$types}
                FOREIGN KEY (clinic_id, stock_location_id) REFERENCES stock_locations(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, item_id) REFERENCES inventory_items(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, lot_id) REFERENCES inventory_lots(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, lot_id, stock_location_id)
                    REFERENCES inventory_lot_locations(clinic_id, lot_id, stock_location_id) ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX stock_balances_untracked ON stock_balances
            (clinic_id, stock_location_id, item_id) WHERE lot_id IS NULL');
        DB::statement('CREATE UNIQUE INDEX stock_balances_tracked ON stock_balances
            (clinic_id, stock_location_id, item_id, lot_id) WHERE lot_id IS NOT NULL');
        DB::statement('CREATE INDEX stock_balances_rebuild ON stock_balances (clinic_id, item_id)');

        // Archived parents remain valid for a historical ledger rebuild.
        $invalid = <<<'SQL'
            NOT EXISTS (
                SELECT 1 FROM inventory_items i JOIN measurement_units u ON u.code = i.base_unit_code
                WHERE i.clinic_id = NEW.clinic_id AND i.id = NEW.item_id
                AND round(NEW.quantity_base, u."precision") = NEW.quantity_base
                AND ((NOT i.lot_tracking AND NEW.lot_id IS NULL) OR (i.lot_tracking AND EXISTS (
                    SELECT 1 FROM inventory_lots l WHERE l.clinic_id = i.clinic_id
                    AND l.id = NEW.lot_id AND l.item_id = i.id)))
            )
            SQL;
        $changed = 'NEW.clinic_id <> OLD.clinic_id OR NEW.stock_location_id <> OLD.stock_location_id
            OR NEW.item_id <> OLD.item_id OR NEW.lot_id IS DISTINCT FROM OLD.lot_id';
        if ($sqlite) {
            // SQLite REPLACE can bypass delete triggers, including through the implicit rowid.
            DB::statement("CREATE TRIGGER stock_balance_insert BEFORE INSERT ON stock_balances
                WHEN {$invalid} OR EXISTS (SELECT 1 FROM stock_balances b WHERE b.rowid = NEW.rowid
                    OR (b.clinic_id = NEW.clinic_id AND b.stock_location_id = NEW.stock_location_id
                        AND b.item_id = NEW.item_id AND b.lot_id IS NEW.lot_id))
                BEGIN SELECT RAISE(ABORT, 'Invalid or duplicate stock balance'); END");
            DB::statement("CREATE TRIGGER stock_balance_update BEFORE UPDATE ON stock_balances
                WHEN NEW.rowid <> OLD.rowid OR {$changed} OR {$invalid}
                BEGIN SELECT RAISE(ABORT, 'Invalid stock balance update'); END");
            DB::statement("CREATE TRIGGER stock_balance_delete BEFORE DELETE ON stock_balances
                BEGIN SELECT RAISE(ABORT, 'Stock balances are retained'); END");
        } else {
            DB::statement("CREATE FUNCTION guard_stock_balance() RETURNS trigger LANGUAGE plpgsql AS \$\$
                BEGIN
                    IF TG_OP = 'DELETE' OR (TG_OP = 'UPDATE' AND ({$changed})) OR {$invalid} THEN
                        RAISE EXCEPTION 'Invalid stock balance change' USING ERRCODE = '23514';
                    END IF;
                    RETURN NEW;
                END; \$\$");
            DB::statement('CREATE TRIGGER stock_balance_guard BEFORE INSERT OR UPDATE OR DELETE ON stock_balances
                FOR EACH ROW EXECUTE FUNCTION guard_stock_balance()');
        }
    }

    public function down(): void
    {
        if (DB::table('stock_balances')->exists()) {
            throw new RuntimeException('Stock balances are retained.');
        }
        Schema::drop('stock_balances');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION guard_stock_balance()');
        }
    }
};
