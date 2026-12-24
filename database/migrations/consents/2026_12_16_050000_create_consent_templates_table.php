<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Consent templates currently require SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE consent_templates (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                consent_code VARCHAR(40) NOT NULL CHECK (
                    length(consent_code) BETWEEN 1 AND 40 AND typeof(consent_code) = 'text'
                    AND instr(consent_code, char(0)) = 0 AND consent_code NOT GLOB '*[^A-Z0-9_]*'
                ),
                consent_type VARCHAR(40) NOT NULL CHECK (
                    length(consent_type) BETWEEN 1 AND 40 AND typeof(consent_type) = 'text'
                    AND instr(consent_type, char(0)) = 0 AND consent_type NOT GLOB '*[^A-Z0-9_]*'
                ),
                is_active BOOLEAN NOT NULL DEFAULT 0 CHECK (is_active IN (0, 1)),
                created_at DATETIME NULL,
                updated_at DATETIME NULL,
                deleted_at DATETIME NULL,
                UNIQUE (clinic_id, consent_code),
                UNIQUE (clinic_id, id),
                CHECK (deleted_at IS NULL OR is_active = 0)
            );
            CREATE INDEX consent_templates_clinic_active ON consent_templates (clinic_id, is_active);

            CREATE TRIGGER consent_templates_guard_update BEFORE UPDATE ON consent_templates
            WHEN OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id
                OR OLD.consent_code IS NOT NEW.consent_code
                OR (OLD.deleted_at IS NOT NULL AND NEW.is_active <> 0)
            BEGIN
                SELECT RAISE(ABORT, 'Consent template identity or restoration conflict');
            END;

            CREATE TRIGGER consent_templates_no_delete BEFORE DELETE ON consent_templates
            BEGIN
                SELECT RAISE(ABORT, 'Consent templates are retained');
            END;

            CREATE TRIGGER consent_templates_no_replace BEFORE INSERT ON consent_templates
            WHEN EXISTS (SELECT 1 FROM consent_templates WHERE id = NEW.id
                OR (clinic_id = NEW.clinic_id AND consent_code = NEW.consent_code))
            BEGIN
                SELECT RAISE(ABORT, 'Consent template identity already exists');
            END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('consent_templates')->exists()) {
            throw new RuntimeException('Cannot drop retained consent templates.');
        }

        Schema::drop('consent_templates');
    }
};
