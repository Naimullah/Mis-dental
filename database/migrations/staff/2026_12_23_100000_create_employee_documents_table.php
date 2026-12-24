<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table 106: private HR files of an employee. The file and its owner never change; a document is archived
 * (deleted_at), never deleted. The employee must belong to the same clinic.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        $timestamp = $sqlite ? 'DATETIME' : 'TIMESTAMPTZ';

        DB::statement(<<<SQL
            CREATE TABLE employee_documents (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                employee_id BIGINT NOT NULL,
                document_type VARCHAR(40) NOT NULL CHECK (document_type IN ('identity', 'contract', 'qualification', 'professional_license', 'other')),
                storage_key VARCHAR(500) NOT NULL CHECK (length(trim(storage_key)) > 0 AND length(storage_key) <= 500),
                mime_type VARCHAR(40) NOT NULL CHECK (mime_type IN ('application/pdf', 'image/jpeg', 'image/png')),
                uploaded_by BIGINT NOT NULL REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_at {$timestamp} NOT NULL,
                deleted_at {$timestamp} NULL,
                FOREIGN KEY (clinic_id, employee_id) REFERENCES employees (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (storage_key)
            )
            SQL);
        DB::statement('CREATE INDEX employee_documents_employee_idx ON employee_documents (clinic_id, employee_id)');
        DB::statement('CREATE INDEX employee_documents_uploaded_by_idx ON employee_documents (uploaded_by)');

        if ($sqlite) {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER employee_documents_identity BEFORE UPDATE ON employee_documents
                WHEN OLD.id IS NOT NEW.id
                    OR OLD.clinic_id IS NOT NEW.clinic_id
                    OR OLD.employee_id IS NOT NEW.employee_id
                    OR OLD.storage_key IS NOT NEW.storage_key
                    OR OLD.mime_type IS NOT NEW.mime_type
                    OR OLD.uploaded_by IS NOT NEW.uploaded_by
                    OR OLD.created_at IS NOT NEW.created_at
                BEGIN
                    SELECT RAISE(ABORT, 'Employee document file is immutable');
                END
                SQL);
            DB::unprepared("CREATE TRIGGER employee_documents_no_delete BEFORE DELETE ON employee_documents
                BEGIN SELECT RAISE(ABORT, 'Employee documents are retained'); END");

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION guard_employee_documents() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Employee documents are retained' USING ERRCODE = '23514'; END IF;
                IF OLD.id IS DISTINCT FROM NEW.id OR OLD.clinic_id IS DISTINCT FROM NEW.clinic_id OR OLD.employee_id IS DISTINCT FROM NEW.employee_id OR OLD.storage_key IS DISTINCT FROM NEW.storage_key OR OLD.mime_type IS DISTINCT FROM NEW.mime_type OR OLD.uploaded_by IS DISTINCT FROM NEW.uploaded_by OR OLD.created_at IS DISTINCT FROM NEW.created_at THEN RAISE EXCEPTION 'Employee document file is immutable' USING ERRCODE = '23514'; END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER employee_documents_guard BEFORE UPDATE OR DELETE ON employee_documents
                FOR EACH ROW EXECUTE FUNCTION guard_employee_documents();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_documents');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS guard_employee_documents()');
        }
    }
};
