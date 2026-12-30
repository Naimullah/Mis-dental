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
        $time = $sqlite ? 'TIMESTAMP' : 'TIMESTAMPTZ';
        $types = $sqlite ? "CHECK (typeof(quantity_base) IN ('integer','real') AND typeof(unit_cost_snapshot) IN ('integer','real'))," : '';
        DB::statement(<<<SQL
            CREATE TABLE treatment_material_usages (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                session_id BIGINT NOT NULL,
                procedure_id BIGINT,
                item_id BIGINT NOT NULL,
                lot_id BIGINT,
                stock_location_id BIGINT NOT NULL,
                quantity_base NUMERIC(18,4) NOT NULL CHECK (quantity_base > 0 AND quantity_base < 100000000000000 AND round(quantity_base,4) = quantity_base),
                unit_cost_snapshot NUMERIC(19,4) NOT NULL CHECK (unit_cost_snapshot >= 0 AND unit_cost_snapshot < 1000000000000000 AND round(unit_cost_snapshot,4) = unit_cost_snapshot),
                posted_at {$time},
                status VARCHAR(40) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','posted','reversed')),
                {$types}
                CHECK ((status = 'draft' AND posted_at IS NULL) OR (status <> 'draft' AND posted_at IS NOT NULL)),
                UNIQUE (clinic_id, id),
                FOREIGN KEY (clinic_id, session_id) REFERENCES treatment_sessions(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, session_id, procedure_id) REFERENCES session_procedures(clinic_id, session_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, item_id) REFERENCES inventory_items(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, lot_id) REFERENCES inventory_lots(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, stock_location_id) REFERENCES stock_locations(clinic_id, id) ON DELETE RESTRICT
            )
            SQL);
        foreach (['clinic_id', 'session_id', 'procedure_id', 'item_id', 'lot_id', 'stock_location_id'] as $field) {
            DB::statement("CREATE INDEX treatment_material_usages_{$field} ON treatment_material_usages ({$field})");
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
    public function guards(): array
    {
        // Stock posting remains unavailable until a ledger enforces one deduction per usage.
        $invalid = "NEW.status <> 'draft' OR NOT EXISTS (
            SELECT 1 FROM treatment_sessions s
            JOIN patients p ON p.clinic_id = s.clinic_id AND p.id = s.patient_id
            JOIN stock_locations l ON l.clinic_id = s.clinic_id AND l.branch_id = s.branch_id
            JOIN inventory_items i ON i.clinic_id = s.clinic_id AND i.id = NEW.item_id
            JOIN measurement_units u ON u.code = i.base_unit_code
            WHERE s.clinic_id = NEW.clinic_id AND s.id = NEW.session_id AND s.status IN ('in_progress','completed')
                AND p.status NOT IN ('merged','deceased') AND l.id = NEW.stock_location_id
                AND l.status = 'active' AND l.deleted_at IS NULL AND i.is_active AND i.deleted_at IS NULL
                AND u.deleted_at IS NULL AND round(NEW.quantity_base, u.\"precision\") = NEW.quantity_base
                AND ((NOT i.lot_tracking AND NEW.lot_id IS NULL) OR (i.lot_tracking AND EXISTS (
                    SELECT 1 FROM inventory_lots b JOIN inventory_lot_locations a ON a.clinic_id = b.clinic_id AND a.lot_id = b.id
                    WHERE b.clinic_id = i.clinic_id AND b.item_id = i.id AND b.id = NEW.lot_id
                        AND b.deleted_at IS NULL AND a.stock_location_id = l.id)))
                AND (NEW.procedure_id IS NULL OR EXISTS (SELECT 1 FROM session_procedures sp
                    WHERE sp.clinic_id = s.clinic_id AND sp.session_id = s.id AND sp.id = NEW.procedure_id
                        AND sp.status IN ('performed','signed'))))";
        $replace = DB::getDriverName() === 'sqlite' ? ' OR EXISTS (SELECT 1 FROM treatment_material_usages WHERE id = NEW.id)' : '';

        return [
            'material_usage_start' => ['treatment_material_usages', 'INSERT', $invalid.$replace],
            'material_usage_edit' => ['treatment_material_usages', 'UPDATE', "{$invalid}
                OR OLD.status <> 'draft' OR NEW.id <> OLD.id OR NEW.clinic_id <> OLD.clinic_id OR NEW.session_id <> OLD.session_id
                OR EXISTS (SELECT 1 FROM session_procedures sp WHERE sp.clinic_id = OLD.clinic_id
                    AND sp.id = OLD.procedure_id AND sp.status = 'entered_in_error')"],
            'material_usage_no_delete' => ['treatment_material_usages', 'DELETE', 'TRUE'],
            'material_usage_unit' => ['inventory_items', 'UPDATE', 'NEW.base_unit_code <> OLD.base_unit_code
                AND EXISTS (SELECT 1 FROM treatment_material_usages m WHERE m.clinic_id = OLD.clinic_id AND m.item_id = OLD.id)'],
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
        Schema::dropIfExists('treatment_material_usages');
    }
};
