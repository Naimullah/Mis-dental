<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Patient document teeth: which teeth of the shared catalog a clinical document shows. A pure link table keyed by
 * document and tooth, with the clinic as tenant key and the user and time that added it. A link can be added only while
 * its document is active, and is never edited, replaced or removed: it takes its history from its document. The unique
 * (clinic_id, id) index on patient_documents is the parent key that keeps a link inside its own clinic. Times are UTC
 * text `Y-m-d H:i:s`. This migration refuses PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Patient document teeth currently require SQLite.');
        }

        DB::transaction(function (): void {
            DB::unprepared(<<<'SQL'
                CREATE UNIQUE INDEX patient_documents_clinic_id ON patient_documents(clinic_id, id);

                CREATE TABLE patient_document_teeth (
                    document_id BIGINT NOT NULL,
                    tooth_id BIGINT NOT NULL REFERENCES teeth(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    created_by BIGINT NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    created_at DATETIME NOT NULL CHECK (datetime(created_at, '+0 seconds') IS created_at),
                    PRIMARY KEY (document_id, tooth_id),
                    FOREIGN KEY (clinic_id, document_id) REFERENCES patient_documents(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
                );
                CREATE INDEX patient_document_teeth_tooth ON patient_document_teeth(tooth_id);
                CREATE INDEX patient_document_teeth_clinic_document ON patient_document_teeth(clinic_id, document_id);
                CREATE INDEX patient_document_teeth_created_by ON patient_document_teeth(created_by);

                CREATE TRIGGER patient_document_teeth_insert BEFORE INSERT ON patient_document_teeth
                WHEN NOT EXISTS (SELECT 1 FROM patient_documents WHERE clinic_id = NEW.clinic_id AND id = NEW.document_id AND status = 'active')
                    OR EXISTS (SELECT 1 FROM patient_document_teeth WHERE document_id = NEW.document_id AND tooth_id = NEW.tooth_id)
                BEGIN SELECT RAISE(ABORT, 'A tooth is added once, to an active document of the same clinic'); END;

                CREATE TRIGGER patient_document_teeth_no_update BEFORE UPDATE ON patient_document_teeth
                BEGIN SELECT RAISE(ABORT, 'Document teeth are retained'); END;

                CREATE TRIGGER patient_document_teeth_no_delete BEFORE DELETE ON patient_document_teeth
                BEGIN SELECT RAISE(ABORT, 'Document teeth are retained'); END;
                SQL);
        });
    }

    public function down(): void
    {
        if (DB::table('patient_document_teeth')->exists()) {
            throw new RuntimeException('Cannot roll back retained document teeth.');
        }

        DB::transaction(function (): void {
            Schema::drop('patient_document_teeth');
            DB::statement('DROP INDEX patient_documents_clinic_id');
        });
    }
};
