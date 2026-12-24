<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $id = DB::getDriverName() === 'sqlite' ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        $timestamp = DB::getDriverName() === 'sqlite' ? 'TIMESTAMP' : 'TIMESTAMPTZ';
        DB::statement(<<<SQL
            CREATE TABLE accounting_periods (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                legal_entity_id BIGINT NOT NULL,
                starts_on DATE NOT NULL,
                ends_on DATE NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'open' CHECK (status IN ('open','closing','closed')),
                closed_by BIGINT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                closed_at {$timestamp} NULL,
                deleted_at TIMESTAMP NULL,
                CHECK (ends_on IS NULL OR ends_on >= starts_on),
                CHECK ((status = 'closed' AND closed_by IS NOT NULL AND closed_at IS NOT NULL) OR (status <> 'closed' AND closed_by IS NULL AND closed_at IS NULL)),
                UNIQUE (clinic_id, id),
                FOREIGN KEY (clinic_id, legal_entity_id) REFERENCES clinic_legal_entities (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX accounting_periods_clinic_entity_closed_by_idx ON accounting_periods (clinic_id, legal_entity_id, closed_by)');
        DB::statement('CREATE INDEX accounting_periods_clinic_status_dates_idx ON accounting_periods (clinic_id, status, starts_on, ends_on)');
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_periods');
    }
};
