<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Patient review validation currently requires SQLite.');
        }

        DB::transaction(fn () => DB::unprepared(<<<'SQL'
            CREATE TABLE patient_reviews (
                id INTEGER PRIMARY KEY AUTOINCREMENT CHECK(id > 0),
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                branch_id BIGINT NOT NULL,
                patient_id BIGINT NOT NULL,
                rating BIGINT NOT NULL CHECK(typeof(rating)='integer' AND rating BETWEEN 1 AND 5),
                review_text TEXT NOT NULL CHECK(typeof(review_text)='text' AND length(review_text)>0),
                consent_id BIGINT NOT NULL,
                moderation_status VARCHAR(40) NOT NULL DEFAULT 'pending'
                    CHECK(moderation_status IN ('pending','published','rejected')),
                published_at DATETIME CHECK(published_at IS NULL OR datetime(published_at,'+0 seconds') IS published_at),
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP CHECK(datetime(created_at,'+0 seconds') IS created_at),
                authored_locale_code VARCHAR(20) REFERENCES locales(code) ON DELETE RESTRICT
                    CHECK(length(authored_locale_code) BETWEEN 1 AND 20),
                deleted_at DATETIME CHECK(deleted_at IS NULL OR datetime(deleted_at,'+0 seconds') IS deleted_at),
                FOREIGN KEY(clinic_id,branch_id) REFERENCES clinic_branches(clinic_id,id) ON DELETE RESTRICT,
                FOREIGN KEY(clinic_id,patient_id) REFERENCES patients(clinic_id,id) ON DELETE RESTRICT,
                FOREIGN KEY(clinic_id,patient_id,consent_id) REFERENCES patient_consents(clinic_id,patient_id,id) ON DELETE RESTRICT,
                CHECK((moderation_status='published') = (published_at IS NOT NULL)),
                CHECK(deleted_at IS NULL OR moderation_status='pending')
            );
            CREATE INDEX review_clinic_branch ON patient_reviews(clinic_id,branch_id,patient_id);
            CREATE INDEX review_branch ON patient_reviews(branch_id);
            CREATE INDEX review_patient ON patient_reviews(patient_id);
            CREATE INDEX review_consent ON patient_reviews(consent_id);
            CREATE INDEX review_language ON patient_reviews(authored_locale_code);
            CREATE TRIGGER review_new BEFORE INSERT ON patient_reviews
            WHEN NEW.moderation_status <> 'pending' OR NEW.deleted_at IS NOT NULL
              OR EXISTS(SELECT 1 FROM patient_reviews WHERE id=NEW.id)
            BEGIN SELECT RAISE(ABORT,'Invalid initial review'); END;
            CREATE TRIGGER review_changes BEFORE UPDATE ON patient_reviews
            WHEN NEW.id IS NOT OLD.id OR NEW.clinic_id IS NOT OLD.clinic_id OR NEW.branch_id IS NOT OLD.branch_id
              OR NEW.patient_id IS NOT OLD.patient_id OR NEW.created_at IS NOT OLD.created_at
              OR (OLD.deleted_at IS NOT NULL AND NEW.deleted_at IS NOT NULL)
              OR (NEW.moderation_status <> 'pending' AND (OLD.moderation_status <> 'pending'
                OR OLD.deleted_at IS NOT NULL OR NEW.review_text IS NOT OLD.review_text
                OR NEW.rating IS NOT OLD.rating OR NEW.consent_id IS NOT OLD.consent_id
                OR NEW.authored_locale_code IS NOT OLD.authored_locale_code))
            BEGIN SELECT RAISE(ABORT,'Invalid review change'); END;
            CREATE TRIGGER review_retain BEFORE DELETE ON patient_reviews
            BEGIN SELECT RAISE(ABORT,'Review history is retained'); END;
            SQL));
    }

    public function down(): void
    {
        if (DB::table('patient_reviews')->exists()) {
            throw new RuntimeException('Retain patient reviews.');
        }
        DB::statement('DROP TABLE patient_reviews');
    }
};
