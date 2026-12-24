<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $id = DB::getDriverName() === 'sqlite' ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        DB::statement(<<<SQL
            CREATE TABLE branch_service_prices (
                id {$id}, clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id BIGINT NOT NULL, clinic_service_id BIGINT NOT NULL,
                currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                unit_price NUMERIC(19,4) NOT NULL CHECK (unit_price >= 0 AND unit_price <= 99999999999.9999),
                effective_from DATE NOT NULL, effective_to DATE NULL,
                is_active BOOLEAN NOT NULL DEFAULT TRUE CHECK (is_active IN (FALSE,TRUE)),
                deleted_at TIMESTAMP NULL,
                CHECK (effective_to IS NULL OR effective_to >= effective_from),
                FOREIGN KEY (clinic_id,branch_id) REFERENCES clinic_branches(clinic_id,id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id,clinic_service_id) REFERENCES clinic_services(clinic_id,id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX branch_service_prices_scope_idx ON branch_service_prices (clinic_id,branch_id,clinic_service_id,currency_code)');
    }
    public function down(): void { Schema::dropIfExists('branch_service_prices'); }
};
