<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(file_get_contents(database_path('sql/s01/patient_medical_conditions.sql')));

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE patient_medical_conditions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                patient_id INTEGER NOT NULL,
                condition_id INTEGER NOT NULL REFERENCES medical_conditions(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                onset_on DATE NOT NULL CHECK (
                    length(onset_on) = 10
                    AND onset_on = strftime('%Y-%m-%d', onset_on)
                ),
                resolved_on DATE NULL CHECK (
                    resolved_on IS NULL OR (
                        length(resolved_on) = 10
                        AND resolved_on = strftime('%Y-%m-%d', resolved_on)
                        AND resolved_on >= onset_on
                    )
                ),
                status VARCHAR(40) NOT NULL CHECK (status IN ('active', 'resolved', 'entered_in_error')),
                notes TEXT NULL CHECK (
                    notes IS NULL OR (
                        instr(notes, char(0)) = 0
                        AND length(notes) BETWEEN 1 AND 5000
                        AND notes = trim(notes)
                    )
                ),
                recorded_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                deleted_at DATETIME NULL,
                CHECK (
                    (status = 'active' AND resolved_on IS NULL)
                    OR (status = 'resolved' AND resolved_on IS NOT NULL)
                    OR (status = 'entered_in_error' AND resolved_on IS NULL)
                ),
                FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id)
                    ON UPDATE RESTRICT ON DELETE RESTRICT
            );
            CREATE INDEX patient_medical_conditions_clinic_idx ON patient_medical_conditions (clinic_id);
            CREATE INDEX patient_medical_conditions_patient_idx ON patient_medical_conditions (patient_id);
            CREATE INDEX patient_medical_conditions_condition_idx ON patient_medical_conditions (condition_id);
            CREATE INDEX patient_medical_conditions_recorder_idx ON patient_medical_conditions (recorded_by);
            CREATE TRIGGER patient_medical_conditions_guard_insert BEFORE INSERT ON patient_medical_conditions
            WHEN EXISTS (SELECT 1 FROM patient_medical_conditions WHERE id = NEW.id)
                OR EXISTS (
                    SELECT 1 FROM patient_medical_conditions
                    WHERE clinic_id = NEW.clinic_id
                        AND patient_id = NEW.patient_id
                        AND condition_id = NEW.condition_id
                        AND deleted_at IS NULL
                        AND status <> 'entered_in_error'
                )
                OR NEW.deleted_at IS NOT NULL
            BEGIN
                SELECT RAISE(ABORT, 'Invalid patient medical condition');
            END;
            CREATE TRIGGER patient_medical_conditions_guard_update BEFORE UPDATE ON patient_medical_conditions
            WHEN OLD.id <> NEW.id
                OR OLD.clinic_id <> NEW.clinic_id
                OR OLD.patient_id <> NEW.patient_id
                OR OLD.condition_id <> NEW.condition_id
                OR OLD.onset_on <> NEW.onset_on
                OR OLD.recorded_by <> NEW.recorded_by
                OR OLD.created_at <> NEW.created_at
                OR (OLD.status <> NEW.status
                    AND NOT (
                        (OLD.status = 'active' AND NEW.status IN ('resolved', 'entered_in_error'))
                        OR (OLD.status = 'resolved' AND NEW.status IN ('active', 'entered_in_error'))
                    ))
                OR (OLD.deleted_at IS NULL AND NEW.deleted_at IS NOT NULL
                    AND NEW.deleted_at < OLD.updated_at)
            BEGIN
                SELECT RAISE(ABORT, 'Invalid patient medical condition change');
            END;
            CREATE TRIGGER patient_medical_conditions_no_delete BEFORE DELETE ON patient_medical_conditions
            BEGIN
                SELECT RAISE(ABORT, 'Patient medical conditions are retained');
            END;
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            if (DB::table('patient_medical_conditions')->exists()) {
                throw new RuntimeException('Cannot drop retained patient_medical_conditions.');
            }
            Schema::drop('patient_medical_conditions');
            DB::statement('DROP FUNCTION guard_patient_medical_conditions()');

            return;
        }

        if (DB::table('patient_medical_conditions')->exists()) {
            throw new RuntimeException('Patient medical conditions are retained.');
        }
        Schema::drop('patient_medical_conditions');
    }
};
