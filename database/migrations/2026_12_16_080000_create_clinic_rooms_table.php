<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Treatment and consultation rooms of a branch. Clinic, branch and code are fixed after creation, a code is never
 * reused (archived rooms keep theirs), and rows are archived, never deleted. An archived room is inactive and can
 * only be restored as inactive. A closed branch takes no new or restored rooms: the service enforces that, because a
 * trigger that reads `clinic_branches` would break every later rebuild of that table (SQLite rename checks triggers).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Clinic rooms currently require SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE clinic_rooms (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id INTEGER NOT NULL,
                code VARCHAR(40) NOT NULL CHECK (
                    typeof(code) = 'text' AND length(code) BETWEEN 1 AND 40 AND instr(code, char(0)) = 0
                    AND code GLOB '[A-Z0-9]*' AND code NOT GLOB '*[^A-Z0-9_-]*'
                ),
                name VARCHAR(180) NOT NULL CHECK (
                    typeof(name) = 'text' AND length(name) BETWEEN 1 AND 180 AND trim(name) <> ''
                    AND instr(name, char(0)) = 0 AND instr(name, char(9)) = 0
                    AND instr(name, char(10)) = 0 AND instr(name, char(13)) = 0
                ),
                room_type VARCHAR(40) NOT NULL CHECK (
                    typeof(room_type) = 'text' AND length(room_type) BETWEEN 1 AND 40
                    AND instr(room_type, char(0)) = 0 AND room_type NOT GLOB '*[^A-Z0-9_]*'
                ),
                is_active BOOLEAN NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
                created_at DATETIME NULL,
                updated_at DATETIME NULL,
                deleted_at DATETIME NULL,
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id)
                    ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (clinic_id, code),
                UNIQUE (clinic_id, id),
                UNIQUE (clinic_id, branch_id, id),
                CHECK (deleted_at IS NULL OR is_active = 0)
            );
            CREATE INDEX clinic_rooms_branch_active ON clinic_rooms (clinic_id, branch_id, is_active);

            CREATE TRIGGER clinic_rooms_guard_insert BEFORE INSERT ON clinic_rooms
            BEGIN
                SELECT RAISE(ABORT, 'Clinic room identity already exists')
                WHERE EXISTS (SELECT 1 FROM clinic_rooms WHERE id = NEW.id
                    OR (clinic_id = NEW.clinic_id AND code = NEW.code));
            END;

            CREATE TRIGGER clinic_rooms_guard_update BEFORE UPDATE ON clinic_rooms
            WHEN OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.branch_id IS NOT NEW.branch_id
                OR OLD.code IS NOT NEW.code
                OR (OLD.deleted_at IS NOT NULL AND NEW.is_active <> 0)
                OR OLD.created_at IS NOT NEW.created_at
            BEGIN
                SELECT RAISE(ABORT, 'Clinic room identity or restoration conflict');
            END;


            CREATE TRIGGER clinic_rooms_no_delete BEFORE DELETE ON clinic_rooms
            BEGIN
                SELECT RAISE(ABORT, 'Clinic rooms are retained');
            END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('clinic_rooms')->exists()) {
            throw new RuntimeException('Cannot drop retained clinic rooms.');
        }

        Schema::drop('clinic_rooms');
    }
};
