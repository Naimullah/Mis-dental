<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(file_get_contents(database_path('sql/s01/patient_communication_methods.sql')));

            return;
        }

        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Patient communication methods are approved for SQLite only.');
        }

        DB::statement(<<<'SQL'
            CREATE TABLE patient_communication_methods (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                patient_id INTEGER NOT NULL,
                method_type VARCHAR(40) NOT NULL CHECK (method_type IN ('phone', 'email', 'whatsapp')),
                value VARCHAR(180) NOT NULL CHECK (length(trim(value)) > 0 AND length(value) <= 180 AND instr(value, char(0)) = 0),
                normalized_value VARCHAR(180) NOT NULL CHECK (length(trim(normalized_value)) > 0 AND length(normalized_value) <= 180 AND instr(normalized_value, char(0)) = 0),
                is_primary BOOLEAN NOT NULL DEFAULT 0 CHECK (is_primary IN (0, 1)),
                verified_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                deleted_at DATETIME NULL,
                FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);

        // The guards abort before SQLite can resolve a conflict by replacing a retained row.
        DB::unprepared(<<<'SQL'
            CREATE INDEX patient_communication_methods_patient_idx
                ON patient_communication_methods (clinic_id, patient_id);
            CREATE UNIQUE INDEX patient_communication_methods_value_unique
                ON patient_communication_methods (clinic_id, patient_id, method_type, normalized_value)
                WHERE deleted_at IS NULL;
            CREATE UNIQUE INDEX patient_communication_methods_primary_unique
                ON patient_communication_methods (clinic_id, patient_id, method_type)
                WHERE is_primary = 1 AND deleted_at IS NULL;

            CREATE TRIGGER patient_communication_methods_guard_insert BEFORE INSERT ON patient_communication_methods
            WHEN EXISTS (SELECT 1 FROM patients WHERE id = NEW.patient_id AND status IN ('deceased', 'merged'))
                OR EXISTS (SELECT 1 FROM patient_communication_methods WHERE id = NEW.id)
                OR (NEW.deleted_at IS NULL AND EXISTS (
                    SELECT 1 FROM patient_communication_methods
                    WHERE clinic_id = NEW.clinic_id AND patient_id = NEW.patient_id AND method_type = NEW.method_type
                        AND deleted_at IS NULL
                        AND (normalized_value = NEW.normalized_value OR (NEW.is_primary = 1 AND is_primary = 1))
                ))
            BEGIN
                SELECT RAISE(ABORT, 'Invalid or duplicate patient communication method');
            END;

            CREATE TRIGGER patient_communication_methods_guard_update BEFORE UPDATE ON patient_communication_methods
            WHEN OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id OR OLD.patient_id <> NEW.patient_id
                OR EXISTS (SELECT 1 FROM patients WHERE id = OLD.patient_id AND status IN ('deceased', 'merged'))
                OR (NEW.deleted_at IS NULL AND EXISTS (
                    SELECT 1 FROM patient_communication_methods
                    WHERE id <> OLD.id AND clinic_id = NEW.clinic_id AND patient_id = NEW.patient_id
                        AND method_type = NEW.method_type AND deleted_at IS NULL
                        AND (normalized_value = NEW.normalized_value OR (NEW.is_primary = 1 AND is_primary = 1))
                ))
            BEGIN
                SELECT RAISE(ABORT, 'Invalid patient communication method change');
            END;

            CREATE TRIGGER patient_communication_methods_no_delete BEFORE DELETE ON patient_communication_methods
            BEGIN
                SELECT RAISE(ABORT, 'Patient communication methods are retained');
            END;
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            if (DB::table('patient_communication_methods')->exists()) {
                throw new RuntimeException('Cannot drop retained patient_communication_methods.');
            }
            Schema::drop('patient_communication_methods');
            DB::statement('DROP FUNCTION guard_patient_communication_methods()');

            return;
        }

        if (DB::table('patient_communication_methods')->exists()) {
            throw new RuntimeException('Cannot drop patient communication methods containing records.');
        }

        Schema::dropIfExists('patient_communication_methods');
    }
};
