<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const RETAIN = ['patient_condition_events', 'patient_allergy_events', 'patient_addresses', 'patient_identity_documents', 'patient_duplicate_reviews'];

    public function up(): void
    {
        $pg = DB::getDriverName() === 'pgsql';
        if (! $pg && DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Unsupported patient registry database.');
        }
        $id = $pg ? 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $clock = $pg ? 'TIMESTAMPTZ' : 'DATETIME';
        $owner = 'clinic_id BIGINT NOT NULL REFERENCES clinics(id), patient_id BIGINT NOT NULL';
        $fk = 'FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id)';
        $timeGuard = $pg ? '' : 'CHECK(datetime(valid_from) IS NOT NULL AND (valid_to IS NULL OR datetime(valid_to) IS NOT NULL)),';
        $dateGuard = $pg ? '' : "CHECK(date(issued_on,'+0 days') IS issued_on AND (expires_on IS NULL OR date(expires_on,'+0 days') IS expires_on)),";
        DB::unprepared(<<<SQL
            CREATE TABLE patient_condition_events (
                id $id, $owner,
                entry_id BIGINT NOT NULL REFERENCES patient_medical_conditions(id),
                from_status VARCHAR(40), to_status VARCHAR(40) NOT NULL,
                onset_on DATE NOT NULL, previous_resolved_on DATE, resolved_on DATE,
                previous_notes_encrypted TEXT, notes_changed BOOLEAN NOT NULL,
                actor_id BIGINT NOT NULL REFERENCES users(id), occurred_at $clock NOT NULL,
                $fk
            );
            CREATE INDEX condition_event_history ON patient_condition_events(clinic_id,patient_id,entry_id,id);
            CREATE TABLE patient_allergy_events (
                id $id, $owner, allergy_id BIGINT NOT NULL REFERENCES patient_allergies(id),
                action VARCHAR(16) NOT NULL CHECK(action IN ('reviewed','updated')),
                actor_id BIGINT NOT NULL REFERENCES users(id), occurred_at $clock NOT NULL,
                $fk
            );
            CREATE INDEX allergy_event_history ON patient_allergy_events(clinic_id,patient_id,allergy_id,id);
            CREATE TABLE patient_duplicate_reviews (
                id $id, clinic_id BIGINT NOT NULL REFERENCES clinics(id),
                candidate_patient_id BIGINT NOT NULL, matched_patient_id BIGINT NOT NULL,
                result VARCHAR(40) CHECK(result IN ('duplicate','distinct','inconclusive')),
                reviewed_by BIGINT REFERENCES users(id), reviewed_at $clock, notes TEXT,
                CHECK(candidate_patient_id <> matched_patient_id),
                CHECK((result IS NULL AND reviewed_by IS NULL AND reviewed_at IS NULL AND notes IS NULL)
                    OR (result IS NOT NULL AND reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL)),
                FOREIGN KEY(clinic_id,candidate_patient_id) REFERENCES patients(clinic_id,id),
                FOREIGN KEY(clinic_id,matched_patient_id) REFERENCES patients(clinic_id,id)
            );
            CREATE UNIQUE INDEX open_patient_pair ON patient_duplicate_reviews(clinic_id,
                (CASE WHEN candidate_patient_id < matched_patient_id THEN candidate_patient_id ELSE matched_patient_id END),
                (CASE WHEN candidate_patient_id < matched_patient_id THEN matched_patient_id ELSE candidate_patient_id END))
                WHERE result IS NULL;
            CREATE INDEX matched_patient_reviews ON patient_duplicate_reviews(clinic_id,matched_patient_id);
            CREATE INDEX candidate_patient_reviews ON patient_duplicate_reviews(clinic_id,candidate_patient_id);
            CREATE TABLE patient_addresses (
                id $id, $owner, address_type VARCHAR(40) NOT NULL CHECK(address_type IN ('home','work','other')),
                country_code CHAR(2) NOT NULL REFERENCES countries(iso2), administrative_area_id BIGINT NOT NULL,
                city_or_locality VARCHAR(160) NOT NULL CHECK(length(trim(city_or_locality)) BETWEEN 1 AND 160),
                neighborhood VARCHAR(160), street_address TEXT NOT NULL CHECK(length(trim(street_address)) BETWEEN 1 AND 1000),
                landmark VARCHAR(160), postal_code VARCHAR(40), valid_from $clock NOT NULL, valid_to $clock,
                created_at $clock NOT NULL, $timeGuard
                CHECK(valid_to IS NULL OR valid_to >= valid_from),
                FOREIGN KEY(country_code, administrative_area_id) REFERENCES administrative_areas(country_code,id), $fk
            );
            CREATE UNIQUE INDEX current_patient_address ON patient_addresses(clinic_id,patient_id,address_type) WHERE valid_to IS NULL;
            CREATE INDEX patient_address_history ON patient_addresses(clinic_id,patient_id,valid_from);
            CREATE TABLE patient_identity_documents (
                id $id, $owner, document_type_id BIGINT NOT NULL, issuing_country_code CHAR(2) NOT NULL REFERENCES countries(iso2),
                document_number_encrypted TEXT NOT NULL CHECK(length(document_number_encrypted)>0),
                document_number_hmac CHAR(64) NOT NULL CHECK(length(document_number_hmac)=64),
                issued_on DATE NOT NULL, expires_on DATE, is_primary BOOLEAN NOT NULL DEFAULT FALSE CHECK(is_primary IN (TRUE,FALSE)),
                verified_at $clock, verified_by BIGINT REFERENCES users(id), created_at $clock NOT NULL,
                $dateGuard
                CHECK(expires_on IS NULL OR expires_on >= issued_on),
                CHECK((verified_at IS NULL) = (verified_by IS NULL)),
                UNIQUE(clinic_id,document_type_id,document_number_hmac),
                FOREIGN KEY(issuing_country_code,document_type_id) REFERENCES identity_document_types(country_code,id), $fk
            );
            CREATE UNIQUE INDEX primary_patient_document ON patient_identity_documents(clinic_id,patient_id) WHERE is_primary;
            CREATE INDEX patient_documents ON patient_identity_documents(clinic_id,patient_id);
            CREATE TABLE patient_contact_challenges (
                method_id BIGINT PRIMARY KEY REFERENCES patient_communication_methods(id),
                $owner, digest CHAR(64), sent_at $clock NOT NULL, expires_at $clock NOT NULL,
                attempts SMALLINT NOT NULL CHECK(attempts BETWEEN 0 AND 5), $fk
            );
            SQL);

        // A resolved episode remains visible and can be followed by a new one.
        if (! $pg) {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER patient_medical_conditions_guard_insert;
                CREATE TRIGGER patient_condition_retain BEFORE UPDATE OF deleted_at ON patient_medical_conditions
                WHEN OLD.deleted_at IS NOT NEW.deleted_at
                BEGIN SELECT RAISE(ABORT,'Retain clinical history'); END;
                CREATE TRIGGER patient_medical_conditions_guard_insert BEFORE INSERT ON patient_medical_conditions
                WHEN NEW.deleted_at IS NOT NULL OR EXISTS (SELECT 1 FROM patient_medical_conditions WHERE id=NEW.id)
                    OR EXISTS (SELECT 1 FROM patient_medical_conditions WHERE clinic_id=NEW.clinic_id AND patient_id=NEW.patient_id
                        AND condition_id=NEW.condition_id AND deleted_at IS NULL AND status='active')
                BEGIN SELECT RAISE(ABORT,'Invalid patient medical condition'); END;
                SQL);
        }
        DB::statement("CREATE UNIQUE INDEX one_active_condition ON patient_medical_conditions(clinic_id,patient_id,condition_id) WHERE status = 'active' AND deleted_at IS NULL");
        $this->protect($pg);
    }

    private function protect(bool $pg): void
    {
        $rules = [
            'patient_condition_events' => [[], 'TRUE'],
            'patient_allergy_events' => [[], 'TRUE'],
            'patient_duplicate_reviews' => [['candidate_patient_id', 'matched_patient_id'], 'OLD.result IS NOT NULL OR NEW.result IS NULL'],
            'patient_addresses' => [['patient_id', 'address_type', 'country_code', 'administrative_area_id', 'city_or_locality', 'neighborhood', 'street_address', 'landmark', 'postal_code', 'valid_from', 'created_at'], 'OLD.valid_to IS NOT NULL OR NEW.valid_to IS NULL'],
            'patient_identity_documents' => [['patient_id', 'document_type_id', 'issuing_country_code', 'document_number_encrypted', 'document_number_hmac', 'issued_on', 'expires_on', 'created_at'],
                'OLD.verified_at IS NOT NULL AND (NEW.verified_at IS DISTINCT FROM OLD.verified_at OR NEW.verified_by IS DISTINCT FROM OLD.verified_by)'],
        ];
        foreach ($rules as $table => [$fields,$rule]) {
            $fixed = implode(' OR ', array_map(fn ($field) => "OLD.$field IS DISTINCT FROM NEW.$field", ['id', 'clinic_id', ...$fields]));
            if ($pg) {
                DB::unprepared(<<<SQL
                    CREATE FUNCTION protect_$table() RETURNS trigger LANGUAGE plpgsql AS \$\$
                    BEGIN
                        IF TG_OP IN ('DELETE','TRUNCATE') THEN RAISE EXCEPTION 'Retain patient evidence'; END IF;
                        IF ($fixed) OR ($rule) THEN RAISE EXCEPTION 'Retain patient evidence'; END IF;
                        RETURN NEW;
                    END; \$\$;
                    CREATE TRIGGER protect_$table BEFORE UPDATE OR DELETE ON $table FOR EACH ROW EXECUTE FUNCTION protect_$table();
                    CREATE TRIGGER retain_$table BEFORE TRUNCATE ON $table FOR EACH STATEMENT EXECUTE FUNCTION protect_$table();
                    SQL);
            } else {
                DB::unprepared(<<<SQL
                    CREATE TRIGGER retain_{$table} BEFORE DELETE ON $table BEGIN SELECT RAISE(ABORT,'Retain patient evidence'); END;
                    CREATE TRIGGER protect_{$table} BEFORE UPDATE ON $table WHEN ($fixed) OR ($rule)
                    BEGIN SELECT RAISE(ABORT,'Retain patient evidence'); END;
                    CREATE TRIGGER replace_{$table} BEFORE INSERT ON $table WHEN EXISTS(SELECT 1 FROM $table WHERE id=NEW.id)
                    BEGIN SELECT RAISE(ABORT,'Retain patient evidence'); END;
                    SQL);
            }
        }
        if (! $pg) {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER prevent_address_replace BEFORE INSERT ON patient_addresses WHEN NEW.valid_to IS NULL AND EXISTS(
                    SELECT 1 FROM patient_addresses WHERE clinic_id=NEW.clinic_id AND patient_id=NEW.patient_id AND address_type=NEW.address_type AND valid_to IS NULL)
                BEGIN SELECT RAISE(ABORT,'Current address exists'); END;
                CREATE TRIGGER prevent_document_replace BEFORE INSERT ON patient_identity_documents WHEN EXISTS(
                    SELECT 1 FROM patient_identity_documents WHERE clinic_id=NEW.clinic_id AND
                    ((patient_id=NEW.patient_id AND is_primary AND NEW.is_primary) OR (document_type_id=NEW.document_type_id AND document_number_hmac=NEW.document_number_hmac)))
                BEGIN SELECT RAISE(ABORT,'Document conflict'); END;
                CREATE TRIGGER prevent_review_replace BEFORE INSERT ON patient_duplicate_reviews WHEN NEW.result IS NULL AND EXISTS(
                    SELECT 1 FROM patient_duplicate_reviews WHERE clinic_id=NEW.clinic_id AND result IS NULL AND
                    ((candidate_patient_id=NEW.candidate_patient_id AND matched_patient_id=NEW.matched_patient_id) OR
                     (candidate_patient_id=NEW.matched_patient_id AND matched_patient_id=NEW.candidate_patient_id)))
                BEGIN SELECT RAISE(ABORT,'Review pending'); END;
                SQL);
        }
    }

    public function down(): void
    {
        foreach ([...self::RETAIN, 'patient_contact_challenges'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Patient registry records must be retained.');
            }
        }
        foreach ([...self::RETAIN, 'patient_contact_challenges'] as $table) {
            Schema::drop($table);
            if (DB::getDriverName() === 'pgsql' && in_array($table, self::RETAIN, true)) {
                DB::statement("DROP FUNCTION protect_$table()");
            }
        }
        DB::statement('DROP INDEX one_active_condition');
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER patient_condition_retain');
            DB::unprepared(<<<'SQL'
                DROP TRIGGER patient_medical_conditions_guard_insert;
                CREATE TRIGGER patient_medical_conditions_guard_insert BEFORE INSERT ON patient_medical_conditions
                WHEN NEW.deleted_at IS NOT NULL OR EXISTS (SELECT 1 FROM patient_medical_conditions WHERE id=NEW.id)
                OR EXISTS (SELECT 1 FROM patient_medical_conditions WHERE clinic_id=NEW.clinic_id AND patient_id=NEW.patient_id
                    AND condition_id=NEW.condition_id AND deleted_at IS NULL AND status<>'entered_in_error')
                BEGIN SELECT RAISE(ABORT,'Invalid patient medical condition'); END;
                SQL);
        }
    }
};
