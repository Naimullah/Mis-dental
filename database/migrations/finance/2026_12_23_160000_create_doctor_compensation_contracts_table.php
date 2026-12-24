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
            CREATE TABLE doctor_compensation_contracts (
                id {$id}, clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                dentist_id BIGINT NOT NULL, legal_entity_id BIGINT NOT NULL,
                compensation_type VARCHAR(40) NOT NULL CHECK (compensation_type IN ('salary','commission','mixed')),
                base_salary NUMERIC(19,4) NULL CHECK (base_salary IS NULL OR base_salary >= 0),
                commission_percent NUMERIC(9,5) NULL CHECK (commission_percent IS NULL OR commission_percent BETWEEN 0 AND 100),
                commission_basis VARCHAR(40) NULL CHECK (commission_basis IS NULL OR commission_basis IN ('gross_collected','net_collected','service_fee')),
                currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                effective_from DATE NOT NULL, effective_to DATE NULL,
                approved_by BIGINT NULL REFERENCES users(id) ON DELETE RESTRICT,
                status VARCHAR(40) NOT NULL CHECK (status IN ('draft','approved','ended')),
                CHECK (effective_to IS NULL OR effective_to >= effective_from),
                CHECK ((compensation_type='salary' AND base_salary IS NOT NULL AND commission_percent IS NULL AND commission_basis IS NULL)
                    OR (compensation_type='commission' AND base_salary IS NULL AND commission_percent IS NOT NULL AND commission_basis IS NOT NULL)
                    OR (compensation_type='mixed' AND base_salary IS NOT NULL AND commission_percent IS NOT NULL AND commission_basis IS NOT NULL)),
                CHECK ((status='approved' AND approved_by IS NOT NULL) OR status <> 'approved'),
                FOREIGN KEY (clinic_id,dentist_id) REFERENCES dentists(clinic_id,id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id,legal_entity_id) REFERENCES clinic_legal_entities(clinic_id,id) ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX doctor_comp_contract_scope_idx ON doctor_compensation_contracts (clinic_id,dentist_id,legal_entity_id,currency_code,approved_by)');
    }

    public function down(): void
    {
        Schema::dropIfExists('doctor_compensation_contracts');
    }
};
