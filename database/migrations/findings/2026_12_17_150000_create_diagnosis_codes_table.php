<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The catalog of dental diagnosis codes that the later diagnoses table will reference by code. One global catalog
 * (no clinic), managed by the platform. A code is capital letters, digits, underscores and an inner dot (for example K02.1), unique among all rows
 * including archived ones, and never changes. Rows are archived, never deleted; only inactive, unprotected codes can be
 * archived and a restored code comes back inactive. The three seeded codes are protected. This migration refuses
 * PostgreSQL, like the other reference catalogs.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Diagnosis codes currently require SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE diagnosis_codes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                code VARCHAR(40) NOT NULL UNIQUE CHECK (
                    typeof(code) = 'text' AND length(code) BETWEEN 1 AND 40
                    AND instr(code, char(0)) = 0 AND code NOT GLOB '*[^A-Z0-9_.]*'
                    AND code NOT GLOB '.*' AND code NOT GLOB '*.' AND instr(code, '..') = 0
                ),
                english_name VARCHAR(160) NOT NULL CHECK (
                    typeof(english_name) = 'text' AND instr(english_name, char(0)) = 0
                    AND length(english_name) BETWEEN 1 AND 160
                    AND english_name = trim(english_name, char(9,10,11,12,13,32,160))
                ),
                is_active BOOLEAN NOT NULL DEFAULT 0 CHECK (typeof(is_active) = 'integer' AND is_active IN (0, 1)),
                created_at DATETIME NULL,
                updated_at DATETIME NULL,
                deleted_at DATETIME NULL,
                CHECK (deleted_at IS NULL OR (is_active = 0 AND code NOT IN ('DENTAL_CARIES', 'PULPITIS', 'GINGIVITIS')))
            );

            CREATE TRIGGER diagnosis_codes_guard_update BEFORE UPDATE ON diagnosis_codes
            WHEN OLD.id IS NOT NEW.id OR OLD.code IS NOT NEW.code
                OR (OLD.deleted_at IS NOT NULL AND NEW.is_active <> 0)
            BEGIN
                SELECT RAISE(ABORT, 'Diagnosis code identity or restoration conflict');
            END;

            CREATE TRIGGER diagnosis_codes_no_delete BEFORE DELETE ON diagnosis_codes
            BEGIN
                SELECT RAISE(ABORT, 'Diagnosis codes are retained');
            END;

            CREATE TRIGGER diagnosis_codes_no_replace BEFORE INSERT ON diagnosis_codes
            WHEN EXISTS (SELECT 1 FROM diagnosis_codes WHERE id = NEW.id OR code = NEW.code)
            BEGIN
                SELECT RAISE(ABORT, 'Diagnosis code identity already exists');
            END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('diagnosis_codes')->exists()) {
            throw new RuntimeException('Cannot drop a populated diagnosis code catalog.');
        }

        Schema::dropIfExists('diagnosis_codes');
    }
};
