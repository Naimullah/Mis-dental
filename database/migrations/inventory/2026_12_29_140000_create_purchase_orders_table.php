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
            CREATE TABLE purchase_orders (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                branch_id BIGINT NOT NULL,
                supplier_id BIGINT,
                po_no VARCHAR(40) NOT NULL CHECK (po_no = trim(po_no) AND length(po_no) BETWEEN 1 AND 40),
                ordered_at {$timestamp} NOT NULL,
                currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON DELETE RESTRICT,
                status VARCHAR(40) NOT NULL DEFAULT 'draft'
                    CHECK (status IN ('draft','approved','partly_received','received','cancelled')),
                approved_by BIGINT REFERENCES users(id) ON DELETE RESTRICT,
                created_at {$timestamp} NOT NULL,
                deleted_at {$timestamp},
                CHECK (deleted_at IS NULL OR status = 'draft'),
                CHECK (status = 'cancelled' OR (status = 'draft' AND approved_by IS NULL)
                    OR (status IN ('approved','partly_received','received') AND approved_by IS NOT NULL)),
                UNIQUE (clinic_id, po_no),
                UNIQUE (clinic_id, id),
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, supplier_id) REFERENCES suppliers(clinic_id, id) ON DELETE RESTRICT
            )
            SQL);
        foreach (['clinic_id', 'branch_id', 'supplier_id', 'currency_code', 'approved_by'] as $column) {
            DB::statement("CREATE INDEX purchase_orders_{$column} ON purchase_orders ({$column})");
        }

        foreach ($this->guards() as $name => [$event, $condition]) {
            if ($sqlite) {
                DB::statement("CREATE TRIGGER {$name} BEFORE {$event} ON purchase_orders
                    WHEN {$condition} BEGIN SELECT RAISE(ABORT, '{$name}'); END");
            } else {
                DB::statement("CREATE FUNCTION {$name}() RETURNS trigger LANGUAGE plpgsql AS \$\$
                    BEGIN
                        IF {$condition} THEN RAISE EXCEPTION '{$name}' USING ERRCODE = '23514'; END IF;
                        RETURN NEW;
                    END; \$\$");
                DB::statement("CREATE TRIGGER {$name} BEFORE {$event} ON purchase_orders FOR EACH ROW EXECUTE FUNCTION {$name}()");
            }
        }
    }

    /** @return array<string,array{string,string}> */
    private function guards(): array
    {
        // Replace the approval and receipt guard only when their evidence tables exist.
        return [
            'purchase_orders_no_delete' => ['DELETE', 'TRUE'],
            'purchase_orders_start' => ['INSERT', "NEW.status <> 'draft' OR NEW.deleted_at IS NOT NULL"],
            'purchase_orders_identity' => ['UPDATE', 'NEW.id <> OLD.id OR NEW.clinic_id <> OLD.clinic_id
                OR NEW.branch_id <> OLD.branch_id OR NEW.po_no <> OLD.po_no OR NEW.created_at <> OLD.created_at'],
            'purchase_orders_workflow' => ['UPDATE', "OLD.status NOT IN ('draft','approved')
                OR (OLD.status = 'approved' AND NEW.status <> 'cancelled')
                OR NEW.approved_by IS DISTINCT FROM OLD.approved_by
                OR NEW.status NOT IN ('draft','cancelled')
                OR (OLD.deleted_at IS NOT NULL AND (NEW.deleted_at IS NOT NULL OR NEW.status <> 'draft'))
                OR ((OLD.deleted_at IS NOT NULL OR NEW.deleted_at IS NOT NULL OR NEW.status <> 'draft')
                    AND (NEW.supplier_id IS DISTINCT FROM OLD.supplier_id
                        OR NEW.currency_code <> OLD.currency_code OR NEW.ordered_at <> OLD.ordered_at))"],
        ];
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_orders');
        if (DB::getDriverName() === 'pgsql') {
            foreach (array_keys($this->guards()) as $name) {
                DB::statement("DROP FUNCTION IF EXISTS {$name}()");
            }
        }
    }
};
