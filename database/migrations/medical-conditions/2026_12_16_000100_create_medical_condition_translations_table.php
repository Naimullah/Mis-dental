<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(file_get_contents(database_path('sql/s01/medical_condition_translations.sql')));

            return;
        }

        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Medical condition translations currently require SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE medical_condition_translations (
                condition_id BIGINT NOT NULL,
                locale_code VARCHAR(20) NOT NULL,
                display_name VARCHAR(160) NOT NULL CHECK (
                    typeof(display_name) = 'text' AND instr(display_name, char(0)) = 0
                    AND length(display_name) BETWEEN 1 AND 160
                    AND display_name = trim(display_name, char(9,10,11,12,13,32,160))
                ),
                description TEXT NULL CHECK (
                    description IS NULL OR (typeof(description) = 'text' AND instr(description, char(0)) = 0
                    AND length(description) BETWEEN 1 AND 5000)
                ),
                deleted_at DATETIME NULL,
                PRIMARY KEY (condition_id, locale_code),
                CONSTRAINT medical_condition_translations_condition_fk FOREIGN KEY (condition_id)
                    REFERENCES medical_conditions (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                CONSTRAINT medical_condition_translations_locale_fk FOREIGN KEY (locale_code)
                    REFERENCES locales (code) ON UPDATE RESTRICT ON DELETE RESTRICT
            ) WITHOUT ROWID;

            CREATE INDEX medical_condition_translations_locale_index
                ON medical_condition_translations (locale_code);

            CREATE TRIGGER medical_condition_translations_guard_update BEFORE UPDATE ON medical_condition_translations
            WHEN OLD.condition_id IS NOT NEW.condition_id OR OLD.locale_code IS NOT NEW.locale_code
            BEGIN
                SELECT RAISE(ABORT, 'Medical condition translation identity is retained');
            END;

            CREATE TRIGGER medical_condition_translations_no_delete BEFORE DELETE ON medical_condition_translations
            BEGIN
                SELECT RAISE(ABORT, 'Medical condition translations are retained');
            END;

            CREATE TRIGGER medical_condition_translations_no_replace BEFORE INSERT ON medical_condition_translations
            WHEN EXISTS (SELECT 1 FROM medical_condition_translations
                WHERE condition_id = NEW.condition_id AND locale_code = NEW.locale_code)
            BEGIN
                SELECT RAISE(ABORT, 'Medical condition translation already exists');
            END;
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            if (DB::table('medical_condition_translations')->exists()) {
                throw new RuntimeException('Cannot drop retained medical_condition_translations.');
            }
            Schema::drop('medical_condition_translations');
            DB::statement('DROP FUNCTION guard_medical_condition_translations()');

            return;
        }

        if (DB::table('medical_condition_translations')->exists()) {
            throw new RuntimeException('Cannot drop populated medical condition translations.');
        }

        Schema::dropIfExists('medical_condition_translations');
    }
};
