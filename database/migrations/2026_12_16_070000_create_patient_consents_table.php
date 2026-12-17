<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Patient consents currently require SQLite.');
        }

        // UTC seconds in SQLite. The immutable version owns the signed language and wording.
        DB::unprepared(<<<'SQL'
            CREATE TABLE patient_consents (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                patient_id INTEGER NOT NULL,
                template_version_id INTEGER NOT NULL,
                consent_status VARCHAR(40) NOT NULL CHECK (consent_status IN ('draft','given','withdrawn','voided')),
                lawful_basis VARCHAR(40) NOT NULL CHECK (
                    typeof(lawful_basis) = 'text' AND length(lawful_basis) BETWEEN 1 AND 40
                    AND instr(lawful_basis, char(0)) = 0 AND length(trim(lawful_basis, char(9,10,11,12,13,32))) > 0
                ),
                captured_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                given_at DATETIME NULL CHECK (given_at IS NULL OR datetime(given_at, '+0 seconds') IS given_at),
                withdrawn_at DATETIME NULL CHECK (withdrawn_at IS NULL OR datetime(withdrawn_at, '+0 seconds') IS withdrawn_at),
                evidence_storage_key VARCHAR(500) NULL CHECK (evidence_storage_key IS NULL OR (
                    typeof(evidence_storage_key) = 'text' AND length(evidence_storage_key) BETWEEN 1 AND 500
                    AND instr(evidence_storage_key, char(0)) = 0 AND length(trim(evidence_storage_key, char(9,10,11,12,13,32))) > 0
                )),
                signer_name VARCHAR(180) NOT NULL CHECK (
                    typeof(signer_name) = 'text' AND length(signer_name) BETWEEN 1 AND 180
                    AND instr(signer_name, char(0)) = 0 AND length(trim(signer_name, char(9,10,11,12,13,32))) > 0
                ),
                signer_relationship VARCHAR(40) NOT NULL CHECK (
                    typeof(signer_relationship) = 'text' AND length(signer_relationship) BETWEEN 1 AND 40
                    AND instr(signer_relationship, char(0)) = 0 AND length(trim(signer_relationship, char(9,10,11,12,13,32))) > 0
                ),
                is_guardian BOOLEAN NOT NULL CHECK (is_guardian IN (0,1)),
                created_at DATETIME NULL,
                updated_at DATETIME NULL,
                UNIQUE (clinic_id, id),
                FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, template_version_id) REFERENCES consent_template_versions(clinic_id, id)
                    ON UPDATE RESTRICT ON DELETE RESTRICT,
                CHECK (
                    (consent_status = 'draft' AND given_at IS NULL AND withdrawn_at IS NULL AND evidence_storage_key IS NULL)
                    OR (consent_status = 'given' AND given_at IS NOT NULL AND withdrawn_at IS NULL)
                    OR (consent_status = 'withdrawn' AND given_at IS NOT NULL AND withdrawn_at IS NOT NULL AND withdrawn_at >= given_at)
                    OR (consent_status = 'voided' AND withdrawn_at IS NULL)
                )
            );
            CREATE INDEX patient_consents_patient ON patient_consents (clinic_id, patient_id);
            CREATE INDEX patient_consents_version ON patient_consents (clinic_id, template_version_id);
            CREATE INDEX patient_consents_captured_by ON patient_consents (captured_by);

            CREATE TRIGGER patient_consents_guard_update BEFORE UPDATE ON patient_consents
            WHEN OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.patient_id IS NOT NEW.patient_id
                OR OLD.template_version_id IS NOT NEW.template_version_id OR OLD.captured_by IS NOT NEW.captured_by
                OR OLD.created_at IS NOT NEW.created_at
                OR OLD.consent_status IN ('withdrawn','voided')
                OR (OLD.consent_status = 'draft' AND NEW.consent_status NOT IN ('draft','given','voided'))
                OR (OLD.consent_status = 'given' AND NEW.consent_status NOT IN ('withdrawn','voided'))
                OR ((OLD.consent_status = 'given' OR NEW.consent_status = 'voided') AND (
                    OLD.lawful_basis IS NOT NEW.lawful_basis OR OLD.given_at IS NOT NEW.given_at
                    OR OLD.signer_name IS NOT NEW.signer_name OR OLD.signer_relationship IS NOT NEW.signer_relationship
                    OR OLD.is_guardian IS NOT NEW.is_guardian OR OLD.evidence_storage_key IS NOT NEW.evidence_storage_key
                ))
            BEGIN
                SELECT RAISE(ABORT, 'Invalid patient consent change');
            END;
            CREATE TRIGGER patient_consents_no_replace BEFORE INSERT ON patient_consents
            WHEN EXISTS (SELECT 1 FROM patient_consents WHERE id = NEW.id)
            BEGIN
                SELECT RAISE(ABORT, 'Patient consent identity already exists');
            END;
            CREATE TRIGGER patient_consents_no_delete BEFORE DELETE ON patient_consents
            BEGIN
                SELECT RAISE(ABORT, 'Patient consents are retained');
            END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('patient_consents')->exists()) {
            throw new RuntimeException('Cannot drop retained patient consents.');
        }

        Schema::dropIfExists('patient_consents');
    }
};
