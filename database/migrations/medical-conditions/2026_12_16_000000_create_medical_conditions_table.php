<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(file_get_contents(database_path('sql/s01/medical_conditions.sql')));

            return;
        }

        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Medical conditions currently require SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE medical_conditions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                code VARCHAR(40) NOT NULL UNIQUE CHECK (
                    typeof(code) = 'text' AND length(code) BETWEEN 1 AND 40
                    AND instr(code, char(0)) = 0 AND code NOT GLOB '*[^A-Z0-9_]*'
                ),
                name VARCHAR(180) NOT NULL CHECK (
                    typeof(name) = 'text' AND instr(name, char(0)) = 0
                    AND length(name) BETWEEN 1 AND 180 AND name = trim(name, char(9,10,11,12,13,32,160))
                ),
                is_active BOOLEAN NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
                created_at DATETIME NULL,
                updated_at DATETIME NULL,
                deleted_at DATETIME NULL,
                CHECK (deleted_at IS NULL OR (is_active = 0 AND code NOT IN
                    ('DIABETES', 'HYPERTENSION', 'ASTHMA', 'HEART_DISEASE')))
            );

            CREATE TRIGGER medical_conditions_guard_update BEFORE UPDATE ON medical_conditions
            WHEN OLD.id IS NOT NEW.id OR OLD.code IS NOT NEW.code
                OR (OLD.deleted_at IS NOT NULL AND NEW.is_active <> 0)
            BEGIN
                SELECT RAISE(ABORT, 'Medical condition identity or restoration conflict');
            END;

            CREATE TRIGGER medical_conditions_no_delete BEFORE DELETE ON medical_conditions
            BEGIN
                SELECT RAISE(ABORT, 'Medical conditions are retained');
            END;

            CREATE TRIGGER medical_conditions_no_replace BEFORE INSERT ON medical_conditions
            WHEN EXISTS (SELECT 1 FROM medical_conditions WHERE id = NEW.id OR code = NEW.code)
            BEGIN
                SELECT RAISE(ABORT, 'Medical condition identity already exists');
            END;
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            if (DB::table('medical_conditions')->exists()) {
                throw new RuntimeException('Cannot drop retained medical_conditions.');
            }
            Schema::drop('medical_conditions');
            DB::statement('DROP FUNCTION guard_medical_conditions()');

            return;
        }

        if (DB::table('medical_conditions')->exists()) {
            throw new RuntimeException('Cannot drop a populated medical condition catalog.');
        }

        Schema::dropIfExists('medical_conditions');
    }
};
