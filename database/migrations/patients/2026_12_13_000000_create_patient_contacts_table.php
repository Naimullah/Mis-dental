<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(file_get_contents(database_path('sql/s01/patient_contacts.sql')));

            return;
        }

        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Patient contacts are approved for SQLite only.');
        }

        DB::statement(<<<'SQL'
            CREATE TABLE patient_contacts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                patient_id INTEGER NOT NULL,
                contact_name VARCHAR(180) NOT NULL CHECK (length(trim(contact_name)) > 0 AND length(contact_name) <= 180 AND instr(contact_name, char(0)) = 0),
                relationship VARCHAR(40) NOT NULL CHECK (relationship IN ('parent', 'spouse', 'child', 'sibling', 'grandparent', 'grandchild', 'other_relative', 'legal_guardian', 'friend', 'other')),
                contact_type VARCHAR(40) NOT NULL CHECK (contact_type IN ('relative', 'guardian', 'caregiver', 'other')),
                phone_e164 VARCHAR(16) NULL CHECK (phone_e164 IS NULL OR (
                    length(phone_e164) BETWEEN 9 AND 16
                    AND substr(phone_e164, 1, 1) = '+'
                    AND substr(phone_e164, 2, 1) <> '0'
                    AND substr(phone_e164, 2) NOT GLOB '*[^0-9]*'
                )),
                email VARCHAR(254) NULL CHECK (email IS NULL OR (
                    length(trim(email)) > 0 AND length(email) <= 254 AND instr(email, '@') > 1
                    AND instr(email, char(0)) = 0 AND email NOT GLOB '*[A-Z ]*'
                )),
                is_emergency BOOLEAN NOT NULL DEFAULT 0 CHECK (is_emergency IN (0, 1)),
                is_primary BOOLEAN NOT NULL DEFAULT 0 CHECK (is_primary IN (0, 1)),
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                deleted_at DATETIME NULL,
                CHECK (phone_e164 IS NOT NULL OR email IS NOT NULL),
                CHECK (NOT (is_primary = 1 AND deleted_at IS NOT NULL)),
                FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);

        // The guards abort before SQLite can resolve a conflict by replacing a retained row.
        // Names are compared trimmed and lower-cased here; the service applies full Unicode folding first.
        DB::unprepared(<<<'SQL'
            CREATE INDEX patient_contacts_patient_idx
                ON patient_contacts (clinic_id, patient_id);
            CREATE UNIQUE INDEX patient_contacts_primary_unique
                ON patient_contacts (clinic_id, patient_id)
                WHERE is_primary = 1 AND deleted_at IS NULL;

            CREATE TRIGGER patient_contacts_guard_insert BEFORE INSERT ON patient_contacts
            WHEN EXISTS (SELECT 1 FROM patients WHERE id = NEW.patient_id AND status IN ('deceased', 'merged'))
                OR EXISTS (SELECT 1 FROM patient_contacts WHERE id = NEW.id)
                OR (NEW.deleted_at IS NULL AND EXISTS (
                    SELECT 1 FROM patient_contacts
                    WHERE clinic_id = NEW.clinic_id AND patient_id = NEW.patient_id AND deleted_at IS NULL
                        AND ((NEW.is_primary = 1 AND is_primary = 1)
                            OR (lower(trim(contact_name)) = lower(trim(NEW.contact_name))
                                AND ((NEW.phone_e164 IS NOT NULL AND phone_e164 = NEW.phone_e164)
                                    OR (NEW.email IS NOT NULL AND email = NEW.email))))
                ))
            BEGIN
                SELECT RAISE(ABORT, 'Invalid or duplicate patient contact');
            END;

            CREATE TRIGGER patient_contacts_guard_update BEFORE UPDATE ON patient_contacts
            WHEN OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id OR OLD.patient_id <> NEW.patient_id
                OR EXISTS (SELECT 1 FROM patients WHERE id = OLD.patient_id AND status IN ('deceased', 'merged'))
                OR (NEW.deleted_at IS NULL AND EXISTS (
                    SELECT 1 FROM patient_contacts
                    WHERE id <> OLD.id AND clinic_id = NEW.clinic_id AND patient_id = NEW.patient_id AND deleted_at IS NULL
                        AND ((NEW.is_primary = 1 AND is_primary = 1)
                            OR (lower(trim(contact_name)) = lower(trim(NEW.contact_name))
                                AND ((NEW.phone_e164 IS NOT NULL AND phone_e164 = NEW.phone_e164)
                                    OR (NEW.email IS NOT NULL AND email = NEW.email))))
                ))
            BEGIN
                SELECT RAISE(ABORT, 'Invalid patient contact change');
            END;

            CREATE TRIGGER patient_contacts_no_delete BEFORE DELETE ON patient_contacts
            BEGIN
                SELECT RAISE(ABORT, 'Patient contacts are retained');
            END;
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            if (DB::table('patient_contacts')->exists()) {
                throw new RuntimeException('Cannot drop retained patient_contacts.');
            }
            Schema::drop('patient_contacts');
            DB::statement('DROP FUNCTION guard_patient_contacts()');

            return;
        }

        if (DB::table('patient_contacts')->exists()) {
            throw new RuntimeException('Cannot drop patient contacts containing records.');
        }

        Schema::dropIfExists('patient_contacts');
    }
};
