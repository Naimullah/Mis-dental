<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Prescription safety reviews currently require SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE prescription_safety_reviews (
                id INTEGER PRIMARY KEY AUTOINCREMENT CHECK (id > 0),
                clinic_id BIGINT NOT NULL REFERENCES clinics(id),
                prescription_id BIGINT NOT NULL,
                patient_allergy_id BIGINT,
                warning_type VARCHAR(40) NOT NULL CHECK (warning_type IN ('allergy','medication','other','overall')),
                finding_text TEXT NOT NULL CHECK (length(trim(finding_text, char(9,10,13,32))) > 0),
                review_status VARCHAR(40) NOT NULL CHECK (review_status IN ('pending','resolved','overridden','completed')),
                reviewed_by BIGINT REFERENCES users(id),
                reviewed_at DATETIME CHECK (reviewed_at IS NULL OR datetime(reviewed_at, '+0 seconds') IS reviewed_at),
                decision_reason TEXT CHECK (decision_reason IS NULL OR length(trim(decision_reason, char(9,10,13,32))) > 0),
                context_fingerprint CHAR(64) NOT NULL CHECK (length(context_fingerprint) = 64 AND context_fingerprint NOT GLOB '*[^0-9a-f]*'),
                FOREIGN KEY (clinic_id, prescription_id) REFERENCES prescriptions(clinic_id, id),
                FOREIGN KEY (clinic_id, patient_allergy_id) REFERENCES patient_allergies(clinic_id, id),
                CHECK ((warning_type = 'allergy') = (patient_allergy_id IS NOT NULL)),
                CHECK ((warning_type = 'overall') = (review_status = 'completed')),
                CHECK ((review_status = 'pending') = (reviewed_by IS NULL)),
                CHECK ((review_status = 'pending') = (reviewed_at IS NULL)),
                CHECK ((review_status IN ('resolved','overridden')) = (decision_reason IS NOT NULL))
            );
            CREATE INDEX rx_reviews_links ON prescription_safety_reviews(clinic_id, prescription_id, patient_allergy_id, reviewed_by);
            CREATE INDEX rx_reviews_allergy ON prescription_safety_reviews(clinic_id, patient_allergy_id);
            CREATE INDEX rx_reviews_reviewer ON prescription_safety_reviews(reviewed_by);
            CREATE INDEX rx_reviews_status ON prescription_safety_reviews(clinic_id, prescription_id, review_status);

            CREATE TRIGGER rx_reviews_insert BEFORE INSERT ON prescription_safety_reviews
            BEGIN
                SELECT RAISE(ABORT, 'Invalid safety review origin')
                WHERE NEW.review_status NOT IN ('pending','completed')
                   OR EXISTS (SELECT 1 FROM prescription_safety_reviews WHERE id = NEW.id)
                   OR NOT EXISTS (SELECT 1 FROM prescriptions p
                       WHERE p.clinic_id = NEW.clinic_id AND p.id = NEW.prescription_id AND p.status = 'draft'
                       AND (NEW.patient_allergy_id IS NULL OR EXISTS (SELECT 1 FROM patient_allergies a
                           WHERE a.clinic_id = p.clinic_id AND a.patient_id = p.patient_id AND a.id = NEW.patient_allergy_id)));
                SELECT RAISE(ABORT, 'Unresolved safety warning')
                WHERE NEW.review_status = 'completed' AND EXISTS (SELECT 1 FROM prescription_safety_reviews
                    WHERE clinic_id = NEW.clinic_id AND prescription_id = NEW.prescription_id AND review_status = 'pending');
            END;

            CREATE TRIGGER rx_reviews_decide BEFORE UPDATE ON prescription_safety_reviews
            WHEN OLD.review_status <> 'pending' OR NEW.review_status NOT IN ('resolved','overridden')
              OR NEW.id IS NOT OLD.id OR NEW.clinic_id IS NOT OLD.clinic_id OR NEW.prescription_id IS NOT OLD.prescription_id
              OR NEW.patient_allergy_id IS NOT OLD.patient_allergy_id OR NEW.warning_type IS NOT OLD.warning_type
              OR NEW.finding_text IS NOT OLD.finding_text
            BEGIN SELECT RAISE(ABORT, 'Invalid safety decision'); END;

            CREATE TRIGGER rx_reviews_retain BEFORE DELETE ON prescription_safety_reviews
            BEGIN SELECT RAISE(ABORT, 'Safety reviews are retained'); END;
            SQL);

        foreach (['INSERT', 'UPDATE'] as $operation) {
            DB::unprepared(<<<SQL
                CREATE TRIGGER rx_reviews_actor_$operation BEFORE $operation ON prescription_safety_reviews
                WHEN NEW.reviewed_by IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM prescriptions p
                    JOIN dentists d ON d.clinic_id = p.clinic_id AND d.id = p.dentist_id
                    JOIN employees e ON e.clinic_id = p.clinic_id AND e.id = d.employee_id
                    WHERE p.clinic_id = NEW.clinic_id AND p.id = NEW.prescription_id AND p.status = 'draft'
                      AND e.user_id = NEW.reviewed_by AND e.status = 'active' AND d.professional_status = 'active')
                BEGIN SELECT RAISE(ABORT, 'Invalid prescription reviewer'); END;
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::table('prescription_safety_reviews')->exists()) {
            throw new RuntimeException('Cannot drop retained safety reviews.');
        }
        Schema::dropIfExists('prescription_safety_reviews');
    }
};
