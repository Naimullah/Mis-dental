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
        $checks = $sqlite ? "CHECK (typeof(quantity) IN ('integer','real') AND typeof(unit_cost_snapshot) IN ('integer','real')),
            CHECK (length(expected_on) = 10 AND date(expected_on, '+0 days') IS expected_on)," : '';
        DB::statement(<<<SQL
            CREATE TABLE purchase_order_items (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                purchase_order_id BIGINT NOT NULL,
                item_id BIGINT NOT NULL,
                quantity NUMERIC(18,4) NOT NULL CHECK (quantity > 0 AND quantity < 100000000000000 AND round(quantity, 4) = quantity),
                unit_cost_snapshot NUMERIC(19,4) NOT NULL CHECK (unit_cost_snapshot >= 0 AND unit_cost_snapshot < 1000000000000000 AND round(unit_cost_snapshot, 4) = unit_cost_snapshot),
                expected_on DATE NOT NULL,
                deleted_at {$timestamp},
                {$checks}
                UNIQUE (clinic_id, id),
                FOREIGN KEY (clinic_id, purchase_order_id) REFERENCES purchase_orders(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, item_id) REFERENCES inventory_items(clinic_id, id) ON DELETE RESTRICT
            )
            SQL);
        foreach (['clinic_id', 'purchase_order_id', 'item_id'] as $field) {
            DB::statement("CREATE INDEX purchase_order_items_{$field} ON purchase_order_items ({$field})");
        }

        $this->dropGuard('purchase_orders', 'purchase_orders_workflow');
        $this->guard('purchase_orders', 'purchase_orders_workflow', 'UPDATE', $this->workflow(true));
        $this->guard('inventory_items', 'purchase_line_base_unit', 'UPDATE', 'NEW.base_unit_code <> OLD.base_unit_code
            AND EXISTS (SELECT 1 FROM purchase_order_items l WHERE l.clinic_id = OLD.clinic_id AND l.item_id = OLD.id)');
        $this->guard('purchase_order_items', 'purchase_line_no_delete', 'DELETE', 'TRUE');

        $invalid = 'NOT EXISTS (SELECT 1 FROM purchase_orders p WHERE p.clinic_id = NEW.clinic_id
            AND p.id = NEW.purchase_order_id AND p.status = \'draft\' AND p.deleted_at IS NULL)
            OR (NEW.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM inventory_items i
                JOIN measurement_units u ON u.code = i.base_unit_code
                WHERE i.clinic_id = NEW.clinic_id AND i.id = NEW.item_id AND i.is_active
                AND i.deleted_at IS NULL AND u.deleted_at IS NULL AND round(NEW.quantity, u."precision") = NEW.quantity))';
        $this->guard('purchase_order_items', 'purchase_line_start', 'INSERT', "NEW.deleted_at IS NOT NULL OR {$invalid}");
        $this->guard('purchase_order_items', 'purchase_line_edit', 'UPDATE', "{$invalid}
            OR NEW.id <> OLD.id OR NEW.clinic_id <> OLD.clinic_id OR NEW.purchase_order_id <> OLD.purchase_order_id
            OR NEW.item_id <> OLD.item_id OR (OLD.deleted_at IS NOT NULL AND NEW.deleted_at IS NOT NULL)
            OR ((OLD.deleted_at IS NOT NULL OR NEW.deleted_at IS NOT NULL)
                AND (NEW.quantity <> OLD.quantity OR NEW.unit_cost_snapshot <> OLD.unit_cost_snapshot OR NEW.expected_on <> OLD.expected_on))");
    }

    private function workflow(bool $lines): string
    {
        $fixed = "OLD.status NOT IN ('draft','approved')
            OR (OLD.status = 'approved' AND NEW.status <> 'cancelled')
            OR (OLD.deleted_at IS NOT NULL AND (NEW.deleted_at IS NOT NULL OR NEW.status <> 'draft'))
            OR ((OLD.deleted_at IS NOT NULL OR NEW.deleted_at IS NOT NULL OR NEW.status <> 'draft')
                AND (NEW.supplier_id IS DISTINCT FROM OLD.supplier_id
                    OR NEW.currency_code <> OLD.currency_code OR NEW.ordered_at <> OLD.ordered_at))";
        if (! $lines) {
            return $fixed." OR NEW.approved_by IS DISTINCT FROM OLD.approved_by OR NEW.status NOT IN ('draft','cancelled')";
        }

        $parent = 'l.clinic_id = OLD.clinic_id AND l.purchase_order_id = OLD.id';

        return $fixed." OR NEW.status NOT IN ('draft','approved','cancelled')
            OR (NEW.status <> 'approved' AND NEW.approved_by IS DISTINCT FROM OLD.approved_by)
            OR ((NEW.currency_code <> OLD.currency_code OR NEW.deleted_at IS DISTINCT FROM OLD.deleted_at)
                AND EXISTS (SELECT 1 FROM purchase_order_items l WHERE {$parent}))
            OR (NEW.status = 'approved' AND (
                NOT EXISTS (SELECT 1 FROM purchase_order_items l WHERE {$parent} AND l.deleted_at IS NULL)
                OR EXISTS (SELECT 1 FROM purchase_order_items l JOIN inventory_items i ON i.clinic_id = l.clinic_id AND i.id = l.item_id
                    WHERE {$parent} AND l.deleted_at IS NULL AND (NOT i.is_active OR i.deleted_at IS NOT NULL))
                OR NOT EXISTS (SELECT 1 FROM user_branch_memberships m JOIN users u ON u.id = m.user_id
                    WHERE m.clinic_id = OLD.clinic_id AND m.branch_id = OLD.branch_id AND m.user_id = NEW.approved_by
                        AND m.status = 'active' AND u.is_active AND u.scope = 'clinic')
            ))";
    }

    private function guard(string $table, string $name, string $event, string $condition): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE TRIGGER {$name} BEFORE {$event} ON {$table}
                WHEN {$condition} BEGIN SELECT RAISE(ABORT, '{$name}'); END");

            return;
        }
        DB::statement("CREATE FUNCTION {$name}() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF {$condition} THEN RAISE EXCEPTION '{$name}' USING ERRCODE = '23514'; END IF;
                RETURN NEW;
            END; \$\$");
        DB::statement("CREATE TRIGGER {$name} BEFORE {$event} ON {$table} FOR EACH ROW EXECUTE FUNCTION {$name}()");
    }

    private function dropGuard(string $table, string $name): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement("DROP TRIGGER {$name}");

            return;
        }
        DB::statement("DROP TRIGGER {$name} ON {$table}");
        DB::statement("DROP FUNCTION {$name}()");
    }

    public function down(): void
    {
        $this->dropGuard('purchase_orders', 'purchase_orders_workflow');
        $this->guard('purchase_orders', 'purchase_orders_workflow', 'UPDATE', $this->workflow(false));
        $this->dropGuard('inventory_items', 'purchase_line_base_unit');
        foreach (['purchase_line_no_delete', 'purchase_line_start', 'purchase_line_edit'] as $name) {
            $this->dropGuard('purchase_order_items', $name);
        }
        Schema::dropIfExists('purchase_order_items');
    }
};
