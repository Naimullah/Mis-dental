<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Patient tooth events currently require SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE patient_tooth_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id BIGINT NOT NULL REFERENCES clinics(id),
                patient_id BIGINT NOT NULL,
                tooth_id BIGINT REFERENCES teeth(id),
                event_type VARCHAR(40) NOT NULL,
                tooth_status_code VARCHAR(40) NOT NULL REFERENCES tooth_status_codes(code),
                examination_id BIGINT,
                procedure_id BIGINT,
                branch_id BIGINT NOT NULL,
                recorded_by BIGINT NOT NULL REFERENCES users(id),
                occurred_at DATETIME NOT NULL CHECK (
                    typeof(occurred_at) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', occurred_at, '+0 seconds') IS occurred_at
                ),
                CHECK (
                    (event_type = 'examination' AND examination_id IS NOT NULL AND procedure_id IS NULL) OR
                    (event_type = 'procedure' AND procedure_id IS NOT NULL AND examination_id IS NULL)
                ),
                FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id),
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id),
                FOREIGN KEY (clinic_id, branch_id, examination_id) REFERENCES examinations(clinic_id, branch_id, id),
                FOREIGN KEY (clinic_id, patient_id, examination_id) REFERENCES examinations(clinic_id, patient_id, id),
                FOREIGN KEY (clinic_id, procedure_id) REFERENCES session_procedures(clinic_id, id),
                FOREIGN KEY (procedure_id, tooth_id) REFERENCES procedure_teeth(procedure_id, tooth_id)
            );
            CREATE INDEX tooth_events_patient_sources ON patient_tooth_events(clinic_id, patient_id, tooth_id, examination_id, procedure_id);
            CREATE INDEX tooth_events_history ON patient_tooth_events(clinic_id, branch_id, patient_id, occurred_at, id);
            CREATE INDEX tooth_events_exam ON patient_tooth_events(clinic_id, examination_id);
            CREATE INDEX tooth_events_procedure ON patient_tooth_events(clinic_id, procedure_id);
            CREATE INDEX tooth_events_tooth ON patient_tooth_events(tooth_id);
            CREATE INDEX tooth_events_status ON patient_tooth_events(tooth_status_code);
            CREATE INDEX tooth_events_recorder ON patient_tooth_events(recorded_by);

            CREATE TRIGGER tooth_events_source BEFORE INSERT ON patient_tooth_events
            BEGIN
                SELECT RAISE(ABORT, 'Tooth events are retained') WHERE EXISTS (
                    SELECT 1 FROM patient_tooth_events WHERE id = NEW.id
                );
                SELECT RAISE(ABORT, 'Inactive tooth status') WHERE NOT EXISTS (
                    SELECT 1 FROM tooth_status_codes WHERE code = NEW.tooth_status_code AND is_active = 1 AND deleted_at IS NULL
                );
                SELECT RAISE(ABORT, 'Invalid tooth examination') WHERE NEW.examination_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM examinations e WHERE e.id = NEW.examination_id AND e.clinic_id = NEW.clinic_id
                        AND e.branch_id = NEW.branch_id AND e.patient_id = NEW.patient_id
                        AND e.status IN ('signed','amended') AND e.examined_at = NEW.occurred_at
                );
                SELECT RAISE(ABORT, 'Invalid tooth procedure') WHERE NEW.procedure_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM session_procedures p
                    JOIN treatment_sessions s ON s.clinic_id = p.clinic_id AND s.id = p.session_id
                    WHERE p.id = NEW.procedure_id AND p.clinic_id = NEW.clinic_id AND s.patient_id = NEW.patient_id
                        AND s.branch_id = NEW.branch_id AND p.status = 'signed' AND p.performed_at = NEW.occurred_at
                );
            END;
            CREATE TRIGGER tooth_events_no_update BEFORE UPDATE ON patient_tooth_events
            BEGIN SELECT RAISE(ABORT, 'Tooth events are retained'); END;
            CREATE TRIGGER tooth_events_no_delete BEFORE DELETE ON patient_tooth_events
            BEGIN SELECT RAISE(ABORT, 'Tooth events are retained'); END;
            CREATE TRIGGER tooth_status_codes_retain_used BEFORE UPDATE OF deleted_at ON tooth_status_codes
            WHEN NEW.deleted_at IS NOT NULL AND EXISTS (
                SELECT 1 FROM patient_tooth_events WHERE tooth_status_code = OLD.code
            )
            BEGIN SELECT RAISE(ABORT, 'Referenced tooth status'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('patient_tooth_events')->exists()) {
            throw new RuntimeException('Cannot drop a populated tooth history.');
        }
        DB::statement('DROP TRIGGER IF EXISTS tooth_status_codes_retain_used');
        Schema::dropIfExists('patient_tooth_events');
    }
};
