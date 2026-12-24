<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Versioned legal wording of a clinic's consent template, one row per template, locale and version.
 * A version's wording, hash, key, locale, code and start never change: a correction is a new version.
 * The only update is ending a version once (`effective_to`, exclusive: the version applies up to but not
 * including that date). Equal start and end dates mean the version never applied. Periods of one template
 * and locale never overlap. Rows are never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Consent template versions currently require SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE consent_template_versions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                template_id INTEGER NOT NULL,
                locale_code VARCHAR(20) NOT NULL REFERENCES locales(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                version_code VARCHAR(40) NOT NULL CHECK (
                    typeof(version_code) = 'text' AND length(version_code) BETWEEN 1 AND 40
                    AND instr(version_code, char(0)) = 0 AND version_code GLOB '[A-Z0-9]*'
                    AND version_code NOT GLOB '*[^A-Z0-9_.-]*'
                ),
                text_hash CHAR(64) NOT NULL CHECK (
                    typeof(text_hash) = 'text' AND length(text_hash) = 64 AND text_hash NOT GLOB '*[^0-9a-f]*'
                ),
                content_storage_key TEXT NOT NULL CHECK (
                    typeof(content_storage_key) = 'text' AND length(content_storage_key) BETWEEN 1 AND 500
                    AND instr(content_storage_key, char(0)) = 0 AND content_storage_key GLOB '[A-Za-z0-9]*'
                    AND content_storage_key NOT GLOB '*[^A-Za-z0-9/_.-]*'
                    AND instr(content_storage_key, '..') = 0 AND instr(content_storage_key, '//') = 0
                    AND content_storage_key NOT GLOB '*/'
                ),
                effective_from DATE NOT NULL CHECK (
                    typeof(effective_from) = 'text' AND date(effective_from) IS NOT NULL AND date(effective_from) = effective_from
                ),
                effective_to DATE NULL CHECK (
                    effective_to IS NULL OR (typeof(effective_to) = 'text' AND date(effective_to) IS NOT NULL
                        AND date(effective_to) = effective_to AND effective_to >= effective_from)
                ),
                created_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_at DATETIME NULL,
                updated_at DATETIME NULL,
                updated_by INTEGER NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, template_id) REFERENCES consent_templates(clinic_id, id)
                    ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (clinic_id, template_id, locale_code, version_code),
                UNIQUE (clinic_id, id)
            );
            CREATE INDEX consent_template_versions_template_locale ON consent_template_versions (clinic_id, template_id, locale_code);
            CREATE INDEX consent_template_versions_locale ON consent_template_versions (locale_code);
            CREATE INDEX consent_template_versions_creator ON consent_template_versions (created_by);

            CREATE TRIGGER consent_template_versions_guard_insert BEFORE INSERT ON consent_template_versions
            BEGIN
                SELECT RAISE(ABORT, 'Consent template version identity already exists')
                WHERE EXISTS (SELECT 1 FROM consent_template_versions WHERE id = NEW.id);
                SELECT RAISE(ABORT, 'Consent template is archived')
                WHERE EXISTS (SELECT 1 FROM consent_templates
                    WHERE id = NEW.template_id AND clinic_id = NEW.clinic_id AND deleted_at IS NOT NULL);
                SELECT RAISE(ABORT, 'Consent template version period overlaps')
                WHERE (NEW.effective_to IS NULL OR NEW.effective_to > NEW.effective_from)
                AND EXISTS (
                    SELECT 1 FROM consent_template_versions v
                    WHERE v.clinic_id = NEW.clinic_id AND v.template_id = NEW.template_id AND v.locale_code = NEW.locale_code
                    AND (v.effective_to IS NULL OR v.effective_to > v.effective_from)
                    AND NEW.effective_from < COALESCE(v.effective_to, '9999-12-31')
                    AND COALESCE(NEW.effective_to, '9999-12-31') > v.effective_from
                );
            END;

            CREATE TRIGGER consent_template_versions_guard_update BEFORE UPDATE ON consent_template_versions
            WHEN OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.template_id IS NOT NEW.template_id
                OR OLD.locale_code IS NOT NEW.locale_code OR OLD.version_code IS NOT NEW.version_code
                OR OLD.text_hash IS NOT NEW.text_hash OR OLD.content_storage_key IS NOT NEW.content_storage_key
                OR OLD.effective_from IS NOT NEW.effective_from OR OLD.created_by IS NOT NEW.created_by
                OR OLD.created_at IS NOT NEW.created_at
                OR (OLD.effective_to IS NOT NULL AND OLD.effective_to IS NOT NEW.effective_to)
            BEGIN
                SELECT RAISE(ABORT, 'Consent template versions are fixed once published');
            END;

            CREATE TRIGGER consent_template_versions_no_back_dating BEFORE UPDATE ON consent_template_versions
            WHEN OLD.effective_to IS NULL AND NEW.effective_to IS NOT NULL AND NEW.effective_to < date('now')
            BEGIN
                SELECT RAISE(ABORT, 'A past period cannot be rewritten');
            END;

            CREATE TRIGGER consent_template_versions_no_delete BEFORE DELETE ON consent_template_versions
            BEGIN
                SELECT RAISE(ABORT, 'Consent template versions are retained');
            END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('consent_template_versions')->exists()) {
            throw new RuntimeException('Cannot drop retained consent template versions.');
        }

        Schema::drop('consent_template_versions');
    }
};
