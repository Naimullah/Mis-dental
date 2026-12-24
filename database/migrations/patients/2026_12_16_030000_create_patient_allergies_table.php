<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(file_get_contents(database_path('sql/s01/patient_allergies.sql')));

            return;
        }

        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Patient allergies are approved for SQLite only.');
        }

        DB::statement(<<<'SQL'
            CREATE TABLE patient_allergies (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                patient_id INTEGER NOT NULL,
                substance_name VARCHAR(180) NOT NULL CHECK (
                    typeof(substance_name) = 'text' AND instr(substance_name, char(0)) = 0
                    AND length(substance_name) BETWEEN 1 AND 180
                    AND substance_name = trim(substance_name, char(9,10,11,12,13,32,160))
                ),
                reaction VARCHAR(160) NOT NULL CHECK (
                    typeof(reaction) = 'text' AND instr(reaction, char(0)) = 0
                    AND length(reaction) BETWEEN 1 AND 160
                    AND reaction = trim(reaction, char(9,10,11,12,13,32,160))
                ),
                severity VARCHAR(40) NOT NULL CHECK (severity IN ('mild', 'moderate', 'severe', 'unknown')),
                status VARCHAR(40) NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'inactive', 'entered_in_error')),
                reviewed_at DATETIME NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                created_by BIGINT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                updated_by BIGINT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);

        // Rows are retired by status, never deleted: prescription safety reviews may cite any allergy.
        DB::unprepared(<<<'SQL'
            CREATE INDEX patient_allergies_patient_idx ON patient_allergies (clinic_id, patient_id);
            CREATE UNIQUE INDEX patient_allergies_tenant_unique ON patient_allergies (clinic_id, id);

            CREATE TRIGGER patient_allergies_guard_insert BEFORE INSERT ON patient_allergies
            WHEN EXISTS (SELECT 1 FROM patient_allergies WHERE id = NEW.id)
                OR EXISTS (SELECT 1 FROM patients WHERE id = NEW.patient_id AND status = 'merged')
            BEGIN
                SELECT RAISE(ABORT, 'Invalid patient allergy');
            END;

            CREATE TRIGGER patient_allergies_guard_update BEFORE UPDATE ON patient_allergies
            WHEN OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id OR OLD.patient_id <> NEW.patient_id
                OR OLD.created_at IS NOT NEW.created_at OR OLD.created_by IS NOT NEW.created_by
                OR (OLD.status = 'entered_in_error' AND (
                    OLD.substance_name IS NOT NEW.substance_name OR OLD.reaction IS NOT NEW.reaction
                    OR OLD.severity IS NOT NEW.severity OR OLD.status IS NOT NEW.status
                    OR OLD.reviewed_at IS NOT NEW.reviewed_at))
                OR (OLD.reviewed_at IS NOT NULL AND (NEW.reviewed_at IS NULL OR NEW.reviewed_at < OLD.reviewed_at))
            BEGIN
                SELECT RAISE(ABORT, 'Invalid patient allergy change');
            END;

            CREATE TRIGGER patient_allergies_no_delete BEFORE DELETE ON patient_allergies
            BEGIN
                SELECT RAISE(ABORT, 'Patient allergies are retained');
            END;
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            if (DB::table('patient_allergies')->exists()) {
                throw new RuntimeException('Cannot drop retained patient_allergies.');
            }
            Schema::drop('patient_allergies');
            DB::statement('DROP FUNCTION guard_patient_allergies()');

            return;
        }

        if (DB::table('patient_allergies')->exists()) {
            throw new RuntimeException('Cannot drop patient allergies containing records.');
        }

        Schema::dropIfExists('patient_allergies');
    }
};
