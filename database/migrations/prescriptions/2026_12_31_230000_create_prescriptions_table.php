<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Prescriptions currently require SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE prescriptions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id BIGINT NOT NULL REFERENCES clinics(id),
                branch_id BIGINT NOT NULL,
                patient_id BIGINT NOT NULL,
                dentist_id BIGINT NOT NULL,
                examination_id BIGINT,
                session_id BIGINT,
                prescription_no VARCHAR(40) NOT NULL CHECK (
                    length(prescription_no) BETWEEN 1 AND 40 AND prescription_no = upper(trim(prescription_no))
                    AND length(trim(prescription_no, char(9,10,11,12,13,32,160))) > 0
                    AND instr(prescription_no,char(0)) = 0
                ),
                status VARCHAR(40) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','signed','cancelled')),
                prescribed_at DATETIME NOT NULL CHECK (
                    typeof(prescribed_at) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', prescribed_at, '+0 seconds') IS prescribed_at
                ),
                signed_at DATETIME CHECK (signed_at IS NULL OR (
                    typeof(signed_at) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', signed_at, '+0 seconds') IS signed_at
                    AND signed_at >= prescribed_at
                )),
                signed_by BIGINT REFERENCES users(id),
                notes TEXT,
                authored_locale_code VARCHAR(20) REFERENCES locales(code) CHECK (length(authored_locale_code) <= 20),
                CHECK ((signed_at IS NULL AND signed_by IS NULL AND status <> 'signed')
                    OR (signed_at IS NOT NULL AND signed_by IS NOT NULL AND status <> 'draft')),
                UNIQUE (clinic_id, id),
                UNIQUE (clinic_id, prescription_no),
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id),
                FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id),
                FOREIGN KEY (clinic_id, dentist_id) REFERENCES dentists(clinic_id, id),
                FOREIGN KEY (clinic_id, examination_id) REFERENCES examinations(clinic_id, id),
                FOREIGN KEY (clinic_id, branch_id, examination_id) REFERENCES examinations(clinic_id, branch_id, id),
                FOREIGN KEY (clinic_id, patient_id, examination_id) REFERENCES examinations(clinic_id, patient_id, id),
                FOREIGN KEY (clinic_id, session_id) REFERENCES treatment_sessions(clinic_id, id),
                FOREIGN KEY (clinic_id, branch_id, session_id) REFERENCES treatment_sessions(clinic_id, branch_id, id),
                FOREIGN KEY (clinic_id, patient_id, session_id) REFERENCES treatment_sessions(clinic_id, patient_id, id)
            );
            CREATE INDEX prescriptions_patient ON prescriptions(clinic_id, branch_id, patient_id, dentist_id, examination_id);
            CREATE INDEX prescriptions_history ON prescriptions(clinic_id, branch_id, status, prescribed_at, id);
            CREATE INDEX prescriptions_dentist ON prescriptions(clinic_id, dentist_id);
            CREATE INDEX prescriptions_exam ON prescriptions(clinic_id, examination_id);
            CREATE INDEX prescriptions_session ON prescriptions(clinic_id, session_id);
            CREATE INDEX prescriptions_signer ON prescriptions(signed_by);
            CREATE INDEX prescriptions_locale ON prescriptions(authored_locale_code);

            CREATE TRIGGER prescriptions_create BEFORE INSERT ON prescriptions
            WHEN NEW.status <> 'draft' OR EXISTS (
                SELECT 1 FROM prescriptions WHERE id = NEW.id
                    OR (clinic_id = NEW.clinic_id AND prescription_no = NEW.prescription_no)
            )
            BEGIN SELECT RAISE(ABORT, 'Prescription must be a new draft'); END;

            CREATE TRIGGER prescriptions_retain BEFORE DELETE ON prescriptions
            BEGIN SELECT RAISE(ABORT, 'Prescriptions are retained'); END;

            CREATE TRIGGER prescriptions_transition BEFORE UPDATE ON prescriptions
            BEGIN
                SELECT RAISE(ABORT, 'Invalid prescription change')
                WHERE NEW.id IS NOT OLD.id OR NEW.clinic_id IS NOT OLD.clinic_id OR NEW.branch_id IS NOT OLD.branch_id
                   OR NEW.patient_id IS NOT OLD.patient_id OR NEW.prescription_no IS NOT OLD.prescription_no
                   OR OLD.status = 'cancelled' OR (OLD.status = 'signed' AND NEW.status <> 'cancelled')
                   OR (NEW.status = 'cancelled' AND (NEW.signed_by IS NOT OLD.signed_by OR NEW.signed_at IS NOT OLD.signed_at))
                   OR (NEW.status <> 'draft' AND (
                        NEW.dentist_id IS NOT OLD.dentist_id OR NEW.examination_id IS NOT OLD.examination_id
                        OR NEW.session_id IS NOT OLD.session_id OR NEW.notes IS NOT OLD.notes
                        OR NEW.authored_locale_code IS NOT OLD.authored_locale_code OR NEW.prescribed_at IS NOT OLD.prescribed_at
                   ));
                SELECT RAISE(ABORT, 'Missing verified prescription signature')
                WHERE NEW.status = 'signed' AND NOT EXISTS (
                    SELECT 1 FROM dentists d JOIN employees e ON e.id = d.employee_id AND e.clinic_id = d.clinic_id
                    JOIN audit_logs l ON l.clinic_id = d.clinic_id AND l.actor_id = e.user_id
                    JOIN audit_log_changes c ON c.audit_log_id = l.id AND c.field = 'issued_items_digest'
                    WHERE d.clinic_id = NEW.clinic_id AND d.id = NEW.dentist_id AND e.user_id = NEW.signed_by
                      AND d.professional_status = 'active' AND e.status = 'active'
                      AND l.action = 'prescription.signed' AND l.entity_type = 'prescription'
                      AND l.entity_id = CAST(NEW.id AS TEXT) AND l.result = 'success'
                );
            END;
            SQL);

        foreach (['INSERT', 'UPDATE'] as $operation) {
            DB::unprepared(<<<SQL
                CREATE TRIGGER prescriptions_sources_{$operation} BEFORE {$operation} ON prescriptions
                WHEN NEW.status <> 'cancelled'
                BEGIN
                    SELECT RAISE(ABORT, 'Invalid examination') WHERE NEW.examination_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM examinations WHERE clinic_id = NEW.clinic_id AND id = NEW.examination_id
                            AND dentist_id = NEW.dentist_id AND branch_id = NEW.branch_id AND patient_id = NEW.patient_id
                    );
                    SELECT RAISE(ABORT, 'Invalid session') WHERE NEW.session_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM treatment_sessions WHERE clinic_id = NEW.clinic_id AND id = NEW.session_id
                            AND dentist_id = NEW.dentist_id AND branch_id = NEW.branch_id AND patient_id = NEW.patient_id
                            AND status <> 'cancelled'
                    );
                END;
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::table('prescriptions')->exists()) {
            throw new RuntimeException('Cannot drop retained prescriptions.');
        }
        Schema::dropIfExists('prescriptions');
    }
};
