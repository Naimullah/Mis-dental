<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(file_get_contents(database_path('sql/s01/patient_medications.sql')));

            return;
        }

        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Patient medications are approved for SQLite only.');
        }

        DB::statement(<<<'SQL'
            CREATE TABLE patient_medications (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                patient_id INTEGER NOT NULL,
                medication_name VARCHAR(180) NOT NULL CHECK (
                    typeof(medication_name) = 'text' AND instr(medication_name, char(0)) = 0
                    AND length(medication_name) BETWEEN 1 AND 180
                    AND medication_name = trim(medication_name, char(9,10,11,12,13,32,160))
                ),
                dose_text TEXT NOT NULL CHECK (
                    typeof(dose_text) = 'text' AND instr(dose_text, char(0)) = 0
                    AND length(dose_text) BETWEEN 1 AND 500
                    AND dose_text = trim(dose_text, char(9,10,11,12,13,32,160))
                ),
                frequency_text TEXT NOT NULL CHECK (
                    typeof(frequency_text) = 'text' AND instr(frequency_text, char(0)) = 0
                    AND length(frequency_text) BETWEEN 1 AND 500
                    AND frequency_text = trim(frequency_text, char(9,10,11,12,13,32,160))
                ),
                started_on DATE NOT NULL CHECK (typeof(started_on) = 'text' AND date(started_on) IS NOT NULL AND date(started_on) = started_on),
                ended_on DATE NULL CHECK (ended_on IS NULL OR (typeof(ended_on) = 'text' AND date(ended_on) IS NOT NULL AND date(ended_on) = ended_on)),
                status VARCHAR(40) NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'stopped', 'entered_in_error')),
                recorded_by BIGINT NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                updated_by BIGINT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                CHECK (ended_on IS NULL OR ended_on >= started_on),
                CHECK ((status = 'active' AND ended_on IS NULL) OR (status = 'stopped' AND ended_on IS NOT NULL) OR status = 'entered_in_error'),
                FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);

        // Rows are retired by status, never deleted. The medication name is fixed after creation:
        // a wrong name is corrected by marking the row entered in error and recording a new one.
        DB::unprepared(<<<'SQL'
            CREATE INDEX patient_medications_patient_idx ON patient_medications (clinic_id, patient_id);
            CREATE INDEX patient_medications_recorder_idx ON patient_medications (recorded_by);

            CREATE TRIGGER patient_medications_guard_insert BEFORE INSERT ON patient_medications
            WHEN EXISTS (SELECT 1 FROM patient_medications WHERE id = NEW.id)
                OR EXISTS (SELECT 1 FROM patients WHERE id = NEW.patient_id AND status = 'merged')
            BEGIN
                SELECT RAISE(ABORT, 'Invalid patient medication');
            END;

            CREATE TRIGGER patient_medications_guard_update BEFORE UPDATE ON patient_medications
            WHEN OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id OR OLD.patient_id <> NEW.patient_id
                OR OLD.recorded_by <> NEW.recorded_by OR OLD.created_at IS NOT NEW.created_at
                OR OLD.medication_name <> NEW.medication_name
                OR (OLD.status = 'entered_in_error' AND (
                    OLD.dose_text IS NOT NEW.dose_text OR OLD.frequency_text IS NOT NEW.frequency_text
                    OR OLD.started_on IS NOT NEW.started_on OR OLD.ended_on IS NOT NEW.ended_on
                    OR OLD.status IS NOT NEW.status))
            BEGIN
                SELECT RAISE(ABORT, 'Invalid patient medication change');
            END;

            CREATE TRIGGER patient_medications_no_delete BEFORE DELETE ON patient_medications
            BEGIN
                SELECT RAISE(ABORT, 'Patient medications are retained');
            END;
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            if (DB::table('patient_medications')->exists()) {
                throw new RuntimeException('Cannot drop retained patient_medications.');
            }
            Schema::drop('patient_medications');
            DB::statement('DROP FUNCTION guard_patient_medications()');

            return;
        }

        if (DB::table('patient_medications')->exists()) {
            throw new RuntimeException('Cannot drop patient medications containing records.');
        }

        Schema::dropIfExists('patient_medications');
    }
};
