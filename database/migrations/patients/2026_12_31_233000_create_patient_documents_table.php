<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const ORIGINAL = 'CREATE INDEX patient_documents ON patient_identity_documents(clinic_id,patient_id)';
    private const PRESERVED = 'CREATE INDEX patient_identity_documents_clinic_patient ON patient_identity_documents(clinic_id,patient_id)';

    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Clinical patient documents currently require SQLite.');
        }

        DB::transaction(function (): void {
            if (DB::table('sqlite_master')->where('name', 'patient_documents')->value('sql') !== self::ORIGINAL) {
                throw new RuntimeException('Unexpected identity document index definition.');
            }
            DB::statement(self::PRESERVED);
            DB::statement('DROP INDEX patient_documents');
            DB::unprepared(<<<'SQL'
                CREATE TABLE patient_documents (
                    id INTEGER PRIMARY KEY AUTOINCREMENT CHECK (id > 0),
                    clinic_id BIGINT NOT NULL REFERENCES clinics(id),
                    patient_id BIGINT NOT NULL,
                    branch_id BIGINT NOT NULL,
                    examination_id BIGINT,
                    session_id BIGINT,
                    document_type VARCHAR(40) NOT NULL CHECK (document_type IN ('radiograph','clinical_photo','lab_report','referral','consent','other')),
                    storage_key VARCHAR(500) NOT NULL UNIQUE CHECK (length(storage_key) = 64 AND storage_key NOT GLOB '*[^0-9a-f]*'),
                    original_name VARCHAR(180) NOT NULL CHECK (length(trim(original_name)) > 0 AND length(original_name) <= 180 AND instr(original_name,char(0)) = 0),
                    mime_type VARCHAR(40) NOT NULL CHECK (mime_type IN ('image/png','image/jpeg','application/pdf')),
                    size_bytes BIGINT NOT NULL CHECK (typeof(size_bytes) = 'integer' AND size_bytes BETWEEN 1 AND 10485760),
                    captured_at DATETIME NOT NULL CHECK (datetime(captured_at,'+0 seconds') IS captured_at),
                    sha256_hex CHAR(64) NOT NULL CHECK (length(sha256_hex) = 64 AND sha256_hex NOT GLOB '*[^0-9a-f]*'),
                    uploaded_by BIGINT NOT NULL REFERENCES users(id),
                    created_at DATETIME NOT NULL CHECK (datetime(created_at,'+0 seconds') IS created_at AND created_at >= captured_at),
                    status VARCHAR(40) NOT NULL DEFAULT 'active' CHECK (status IN ('active','superseded','entered_in_error')),
                    content_locale_code VARCHAR(20) REFERENCES locales(code) CHECK (length(content_locale_code) <= 20),
                    CHECK (document_type NOT IN ('radiograph','clinical_photo') OR mime_type <> 'application/pdf'),
                    FOREIGN KEY (clinic_id,patient_id) REFERENCES patients(clinic_id,id),
                    FOREIGN KEY (clinic_id,branch_id) REFERENCES clinic_branches(clinic_id,id),
                    FOREIGN KEY (clinic_id,branch_id,examination_id) REFERENCES examinations(clinic_id,branch_id,id),
                    FOREIGN KEY (clinic_id,patient_id,examination_id) REFERENCES examinations(clinic_id,patient_id,id),
                    FOREIGN KEY (clinic_id,branch_id,session_id) REFERENCES treatment_sessions(clinic_id,branch_id,id),
                    FOREIGN KEY (clinic_id,patient_id,session_id) REFERENCES treatment_sessions(clinic_id,patient_id,id)
                );
                CREATE INDEX clinical_documents_links ON patient_documents(clinic_id,patient_id,branch_id,examination_id,session_id);
                CREATE INDEX clinical_documents_history ON patient_documents(clinic_id,branch_id,patient_id,status,captured_at,id);
                CREATE INDEX clinical_documents_exam ON patient_documents(clinic_id,examination_id);
                CREATE INDEX clinical_documents_session ON patient_documents(clinic_id,session_id);
                CREATE INDEX clinical_documents_uploader ON patient_documents(uploaded_by);
                CREATE INDEX clinical_documents_locale ON patient_documents(content_locale_code);

                CREATE TRIGGER clinical_documents_insert BEFORE INSERT ON patient_documents
                WHEN NEW.status <> 'active' OR EXISTS (SELECT 1 FROM patient_documents WHERE id = NEW.id OR storage_key = NEW.storage_key)
                BEGIN SELECT RAISE(ABORT, 'Invalid document origin'); END;

                CREATE TRIGGER clinical_documents_retain BEFORE DELETE ON patient_documents
                BEGIN SELECT RAISE(ABORT, 'Clinical documents are retained'); END;

                CREATE TRIGGER clinical_documents_correct BEFORE UPDATE ON patient_documents
                WHEN OLD.status <> 'active' OR NEW.status NOT IN ('superseded','entered_in_error')
                    OR OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.branch_id IS NOT NEW.branch_id
                    OR OLD.patient_id IS NOT NEW.patient_id OR OLD.examination_id IS NOT NEW.examination_id
                    OR OLD.session_id IS NOT NEW.session_id OR OLD.document_type IS NOT NEW.document_type
                    OR OLD.storage_key IS NOT NEW.storage_key OR OLD.original_name IS NOT NEW.original_name
                    OR OLD.mime_type IS NOT NEW.mime_type OR OLD.size_bytes IS NOT NEW.size_bytes
                    OR OLD.sha256_hex IS NOT NEW.sha256_hex OR OLD.captured_at IS NOT NEW.captured_at
                    OR OLD.uploaded_by IS NOT NEW.uploaded_by OR OLD.created_at IS NOT NEW.created_at
                    OR OLD.content_locale_code IS NOT NEW.content_locale_code
                    OR NOT EXISTS (
                        SELECT 1 FROM audit_logs a JOIN audit_log_changes c ON c.audit_log_id = a.id AND c.field = 'reason_code'
                        WHERE a.clinic_id = OLD.clinic_id AND a.entity_type = 'patient_document' AND a.entity_id = CAST(OLD.id AS TEXT)
                          AND a.action = 'patient_document.' || NEW.status AND a.result = 'success'
                          AND (NEW.status <> 'superseded' OR EXISTS (
                              SELECT 1 FROM audit_log_changes x JOIN patient_documents d ON CAST(d.id AS TEXT) = x.new_value
                              WHERE x.audit_log_id = a.id AND x.field = 'replacement_id' AND d.id <> OLD.id AND d.status = 'active'
                              AND d.clinic_id = OLD.clinic_id AND d.branch_id = OLD.branch_id AND d.patient_id = OLD.patient_id)))
                BEGIN SELECT RAISE(ABORT, 'Invalid document correction'); END;
                SQL);
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            if (DB::table('patient_documents')->exists()
                || DB::table('sqlite_master')->where('name', 'patient_identity_documents_clinic_patient')->value('sql') !== self::PRESERVED) {
                throw new RuntimeException('Cannot roll back retained documents or changed indexes.');
            }
            DB::statement('DROP TABLE patient_documents');
            DB::statement(self::ORIGINAL);
            DB::statement('DROP INDEX patient_identity_documents_clinic_patient');
        });
    }
};
