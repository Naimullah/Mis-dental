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
        $dates = $sqlite ? "CHECK (expiry_date IS NULL OR (length(expiry_date) = 10 AND date(expiry_date, '+0 days') IS expiry_date)),
            CHECK (received_on IS NULL OR (length(received_on) = 10 AND date(received_on, '+0 days') IS received_on))," : '';
        DB::statement(<<<SQL
            CREATE TABLE inventory_lots (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                item_id BIGINT NOT NULL,
                lot_code VARCHAR(40) NOT NULL CHECK (lot_code = trim(lot_code) AND length(lot_code) BETWEEN 1 AND 40),
                expiry_date DATE,
                manufacturer VARCHAR(160) CHECK (length(trim(manufacturer)) > 0 AND length(manufacturer) <= 160),
                received_on DATE,
                deleted_at {$timestamp},
                {$dates}
                CHECK (received_on <= expiry_date),
                UNIQUE (clinic_id, id),
                FOREIGN KEY (clinic_id, item_id) REFERENCES inventory_items(clinic_id, id) ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX inventory_lots_code ON inventory_lots (clinic_id, item_id, lower(lot_code))');
        DB::statement('CREATE INDEX inventory_lots_item ON inventory_lots (clinic_id, item_id)');
        DB::statement(<<<'SQL'
            CREATE TABLE inventory_lot_locations (
                clinic_id BIGINT NOT NULL,
                lot_id BIGINT NOT NULL,
                stock_location_id BIGINT NOT NULL,
                PRIMARY KEY (clinic_id, lot_id, stock_location_id),
                FOREIGN KEY (clinic_id, lot_id) REFERENCES inventory_lots(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, stock_location_id) REFERENCES stock_locations(clinic_id, id) ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX inventory_lot_location_lookup ON inventory_lot_locations (clinic_id, stock_location_id)');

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
        $invalidItem = 'NEW.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM inventory_items i
            WHERE i.clinic_id = NEW.clinic_id AND i.id = NEW.item_id AND i.deleted_at IS NULL
              AND i.is_active AND i.lot_tracking AND (NOT i.expiry_tracking OR NEW.expiry_date IS NOT NULL))';

        return [
            'lot_no_delete' => ['inventory_lots', 'DELETE', 'TRUE'],
            'lot_identity' => ['inventory_lots', 'UPDATE', 'OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id
                OR OLD.item_id <> NEW.item_id OR OLD.lot_code <> NEW.lot_code'],
            'lot_item_insert' => ['inventory_lots', 'INSERT', $invalidItem],
            'lot_item_update' => ['inventory_lots', 'UPDATE', $invalidItem],
            'lot_item_in_use' => ['inventory_items', 'UPDATE', 'EXISTS (SELECT 1 FROM inventory_lots l
                WHERE l.clinic_id = OLD.clinic_id AND l.item_id = OLD.id AND l.deleted_at IS NULL
                  AND (NEW.deleted_at IS NOT NULL OR NOT NEW.is_active OR NOT NEW.lot_tracking
                    OR (NEW.expiry_tracking AND l.expiry_date IS NULL)))'],
            'lot_location_insert' => ['inventory_lot_locations', 'INSERT', "NOT EXISTS (SELECT 1 FROM stock_locations s
                JOIN inventory_lots l ON l.clinic_id = s.clinic_id WHERE s.clinic_id = NEW.clinic_id
                AND l.id = NEW.lot_id AND l.deleted_at IS NULL AND s.id = NEW.stock_location_id
                AND s.deleted_at IS NULL AND s.status = 'active')"],
            'lot_location_identity' => ['inventory_lot_locations', 'UPDATE', 'TRUE'],
            'lot_location_in_use' => ['stock_locations', 'UPDATE', "(NEW.status <> 'active' OR NEW.deleted_at IS NOT NULL)
                AND EXISTS (SELECT 1 FROM inventory_lot_locations a WHERE a.clinic_id = OLD.clinic_id AND a.stock_location_id = OLD.id)"],
            'lot_assigned' => ['inventory_lots', 'UPDATE', 'NEW.deleted_at IS NOT NULL AND EXISTS (
                SELECT 1 FROM inventory_lot_locations a WHERE a.clinic_id = OLD.clinic_id AND a.lot_id = OLD.id)'],
        ];
    }

    public function down(): void
    {
        foreach ($this->guards() as $name => [$table]) {
            if (DB::getDriverName() === 'sqlite') {
                DB::statement("DROP TRIGGER IF EXISTS {$name}");
            } else {
                DB::statement("DROP TRIGGER IF EXISTS {$name} ON {$table}");
                DB::statement("DROP FUNCTION IF EXISTS {$name}()");
            }
        }
        Schema::dropIfExists('inventory_lot_locations');
        Schema::dropIfExists('inventory_lots');
    }
};
