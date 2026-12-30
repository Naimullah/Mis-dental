<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Table 160. Approval, shipping and receipt stay closed until their evidence tables exist. */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'pgsql'], true)) {
            throw new RuntimeException('Stock transfers require SQLite or PostgreSQL.');
        }
        $sqlite = $driver === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        $timestamp = $sqlite ? 'TIMESTAMP' : 'TIMESTAMPTZ';

        DB::statement(<<<SQL
            CREATE TABLE stock_transfers (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON DELETE RESTRICT,
                transfer_no VARCHAR(40) NOT NULL CHECK (transfer_no = trim(transfer_no) AND length(transfer_no) BETWEEN 1 AND 40),
                from_location_id BIGINT NOT NULL,
                to_location_id BIGINT NOT NULL,
                status VARCHAR(40) NOT NULL DEFAULT 'requested'
                    CHECK (status IN ('requested','approved','shipped','received','cancelled')),
                requested_by BIGINT NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
                approved_by BIGINT REFERENCES users (id) ON DELETE RESTRICT,
                shipped_at {$timestamp},
                received_at {$timestamp},
                deleted_at {$timestamp},
                CHECK (from_location_id <> to_location_id),
                CHECK (status = 'cancelled' OR (status = 'requested' AND approved_by IS NULL)
                    OR (status IN ('approved','shipped','received') AND approved_by IS NOT NULL)),
                CHECK ((status IN ('shipped','received')) = (shipped_at IS NOT NULL)),
                CHECK ((status = 'received') = (received_at IS NOT NULL)),
                CHECK (deleted_at IS NULL OR status = 'requested'),
                UNIQUE (clinic_id, transfer_no),
                UNIQUE (clinic_id, id),
                FOREIGN KEY (clinic_id, from_location_id) REFERENCES stock_locations (clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, to_location_id) REFERENCES stock_locations (clinic_id, id) ON DELETE RESTRICT
            )
            SQL);
        foreach (['clinic_id', 'from_location_id', 'to_location_id', 'requested_by', 'approved_by'] as $column) {
            DB::statement("CREATE INDEX stock_transfers_{$column} ON stock_transfers ({$column})");
        }

        foreach ($this->guards() as $name => [$event, $condition]) {
            if ($sqlite) {
                DB::statement("CREATE TRIGGER {$name} BEFORE {$event} ON stock_transfers
                    WHEN {$condition} BEGIN SELECT RAISE(ABORT, '{$name}'); END");
            } else {
                $row = $event === 'DELETE' ? 'OLD' : 'NEW';
                DB::statement("CREATE FUNCTION {$name}() RETURNS trigger LANGUAGE plpgsql AS \$\$
                    BEGIN
                        IF {$condition} THEN RAISE EXCEPTION '{$name}' USING ERRCODE = '23514'; END IF;
                        RETURN {$row};
                    END; \$\$");
                DB::statement("CREATE TRIGGER {$name} BEFORE {$event} ON stock_transfers FOR EACH ROW EXECUTE FUNCTION {$name}()");
            }
        }
    }

    /** @return array<string,array{string,string}> */
    private function guards(): array
    {
        // A later table replaces the workflow guard when it can prove approval, shipment and receipt.
        return [
            'stock_transfers_no_delete' => ['DELETE', 'TRUE'],
            'stock_transfers_start' => ['INSERT', "NEW.status <> 'requested' OR NEW.deleted_at IS NOT NULL"],
            'stock_transfers_identity' => ['UPDATE', 'NEW.id <> OLD.id OR NEW.clinic_id <> OLD.clinic_id
                OR NEW.transfer_no <> OLD.transfer_no OR NEW.requested_by <> OLD.requested_by'],
            'stock_transfers_workflow' => ['UPDATE', "OLD.status <> 'requested'
                OR NEW.status NOT IN ('requested','cancelled')
                OR (OLD.deleted_at IS NOT NULL AND (NEW.deleted_at IS NOT NULL OR NEW.status <> 'requested'))
                OR ((OLD.deleted_at IS NOT NULL OR NEW.deleted_at IS NOT NULL OR NEW.status <> 'requested')
                    AND (NEW.from_location_id <> OLD.from_location_id OR NEW.to_location_id <> OLD.to_location_id))"],
        ];
    }

    public function down(): void
    {
        if (Schema::hasTable('stock_transfers') && DB::table('stock_transfers')->exists()) {
            throw new RuntimeException('Stock transfers hold records; the table is not dropped.');
        }
        Schema::dropIfExists('stock_transfers');
        if (DB::getDriverName() === 'pgsql') {
            foreach (array_keys($this->guards()) as $name) {
                DB::statement("DROP FUNCTION IF EXISTS {$name}()");
            }
        }
    }
};
