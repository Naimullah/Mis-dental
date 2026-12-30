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
        $timestamp = $sqlite ? 'TIMESTAMP' : 'TIMESTAMPTZ';
        DB::statement(<<<SQL
            CREATE TABLE goods_receipts (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                branch_id BIGINT NOT NULL,
                purchase_order_id BIGINT NOT NULL,
                supplier_id BIGINT,
                receipt_no VARCHAR(40) NOT NULL CHECK (length(receipt_no) BETWEEN 1 AND 40 AND receipt_no = trim(receipt_no)),
                received_at {$timestamp},
                status VARCHAR(40) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','posted','reversed')),
                received_by BIGINT REFERENCES users(id) ON DELETE RESTRICT,
                CHECK ((status = 'draft' AND received_at IS NULL AND received_by IS NULL)
                    OR (status IN ('posted','reversed') AND received_at IS NOT NULL AND received_by IS NOT NULL)),
                UNIQUE (clinic_id, receipt_no),
                UNIQUE (clinic_id, id),
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, purchase_order_id) REFERENCES purchase_orders(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, supplier_id) REFERENCES suppliers(clinic_id, id) ON DELETE RESTRICT
            )
            SQL);
        foreach (['clinic_id', 'branch_id', 'purchase_order_id', 'supplier_id', 'received_by'] as $column) {
            DB::statement("CREATE INDEX goods_receipts_{$column} ON goods_receipts ({$column})");
        }
        if ($sqlite) {
            // SQLite REPLACE can implicitly delete a conflicting row without firing the deletion guard.
            foreach (['INSERT', 'UPDATE'] as $event) {
                $conflict = $event === 'INSERT'
                    ? 'id = NEW.id OR (clinic_id = NEW.clinic_id AND receipt_no = NEW.receipt_no)'
                    : 'id <> OLD.id AND clinic_id = NEW.clinic_id AND receipt_no = NEW.receipt_no';
                DB::statement("CREATE TRIGGER goods_receipts_no_replace_{$event} BEFORE {$event} ON goods_receipts
                    WHEN EXISTS (SELECT 1 FROM goods_receipts WHERE {$conflict})
                    BEGIN SELECT RAISE(ABORT, 'UNIQUE constraint failed: goods_receipts.clinic_id, goods_receipts.receipt_no'); END");
            }
        }
        foreach ($this->guards() as $name => [$table, $event, $condition]) {
            if ($sqlite) {
                DB::statement("CREATE TRIGGER {$name} BEFORE {$event} ON {$table}
                    WHEN {$condition} BEGIN SELECT RAISE(ABORT, '{$name}'); END");
            } else {
                DB::statement("CREATE FUNCTION {$name}() RETURNS trigger LANGUAGE plpgsql AS \$\$
                    BEGIN
                        IF {$condition} THEN RAISE EXCEPTION '{$name}' USING ERRCODE = '23514'; END IF;
                        RETURN NEW;
                    END; \$\$");
                DB::statement("CREATE TRIGGER {$name} BEFORE {$event} ON {$table} FOR EACH ROW EXECUTE FUNCTION {$name}()");
            }
        }
    }

    /** @return array<string,array{string,string,string}> */
    private function guards(): array
    {
        // Only a later posting migration with receipt lines and a stock ledger may relax this guard.
        $invalid = "NEW.status <> 'draft' OR NOT EXISTS (
            SELECT 1 FROM purchase_orders p JOIN clinic_branches b ON b.clinic_id = p.clinic_id AND b.id = p.branch_id
            JOIN clinics c ON c.id = p.clinic_id
            WHERE p.clinic_id = NEW.clinic_id AND p.id = NEW.purchase_order_id AND p.branch_id = NEW.branch_id
                AND p.deleted_at IS NULL AND p.status IN ('approved','partly_received')
                AND b.status = 'active' AND c.status = 'active'
                AND p.supplier_id IS NOT DISTINCT FROM NEW.supplier_id
                AND (p.supplier_id IS NULL OR EXISTS (SELECT 1 FROM suppliers s
                    WHERE s.clinic_id = p.clinic_id AND s.id = p.supplier_id AND s.status = 'active' AND s.deleted_at IS NULL)))";

        return [
            'goods_receipts_start' => ['goods_receipts', 'INSERT', $invalid],
            'goods_receipts_edit' => ['goods_receipts', 'UPDATE', "{$invalid}
                OR OLD.status <> 'draft' OR NEW.id <> OLD.id OR NEW.clinic_id <> OLD.clinic_id
                OR NEW.branch_id <> OLD.branch_id OR NEW.purchase_order_id <> OLD.purchase_order_id
                OR NEW.supplier_id IS DISTINCT FROM OLD.supplier_id"],
            'goods_receipts_no_delete' => ['goods_receipts', 'DELETE', 'TRUE'],
            'goods_receipts_keep_order' => ['purchase_orders', 'UPDATE', "NEW.status = 'cancelled'
                AND EXISTS (SELECT 1 FROM goods_receipts r WHERE r.clinic_id = OLD.clinic_id AND r.purchase_order_id = OLD.id)"],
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
        Schema::dropIfExists('goods_receipts');
    }
};
