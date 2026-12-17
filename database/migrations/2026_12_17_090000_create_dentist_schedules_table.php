<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Weekly working periods of a dentist at a branch. Weekday is ISO 1 (Monday) to 7 (Sunday); times are branch-local
 * "HH:MM" text (SQLite has no TIME type; `branch_working_hours` does the same). Clinic, branch, dentist and weekday
 * are fixed after creation, rows are archived and never deleted, and an archived row is inactive and restores
 * inactive. Two active, unarchived periods of one dentist may not overlap in weekday, time and dates (touching ends
 * are allowed), across all branches. Dentist assignment, working-hours and closed-branch rules live in the service,
 * because triggers that read other tables break later rebuilds of those tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Dentist schedules currently require SQLite.');
        }

        $time = static fn (string $c): string => "typeof({$c}) = 'text' AND {$c} GLOB '[0-2][0-9]:[0-5][0-9]' AND substr({$c}, 1, 2) <= '23'";
        $minutes = static fn (string $c): string => "(CAST(substr({$c}, 1, 2) AS INTEGER) * 60 + CAST(substr({$c}, 4, 2) AS INTEGER))";
        $date = static fn (string $c): string => "typeof({$c}) = 'text' AND date({$c}, '+0 days') IS {$c}";
        $overlap = <<<'SQL'
            NEW.status = 'active' AND NEW.deleted_at IS NULL AND EXISTS (
                SELECT 1 FROM dentist_schedules o
                WHERE o.id IS NOT NEW.id AND o.dentist_id = NEW.dentist_id AND o.weekday = NEW.weekday
                    AND o.status = 'active' AND o.deleted_at IS NULL
                    AND o.starts_at_local < NEW.ends_at_local AND NEW.starts_at_local < o.ends_at_local
                    AND (o.effective_to IS NULL OR NEW.effective_from <= o.effective_to)
                    AND (NEW.effective_to IS NULL OR o.effective_from <= NEW.effective_to)
            )
            SQL;

        DB::unprepared(<<<SQL
            CREATE TABLE dentist_schedules (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id INTEGER NOT NULL,
                dentist_id INTEGER NOT NULL,
                weekday SMALLINT NOT NULL CHECK (typeof(weekday) = 'integer' AND weekday BETWEEN 1 AND 7),
                starts_at_local VARCHAR(5) NOT NULL CHECK ({$time('starts_at_local')}),
                ends_at_local VARCHAR(5) NOT NULL CHECK ({$time('ends_at_local')}),
                slot_minutes SMALLINT NOT NULL CHECK (
                    typeof(slot_minutes) = 'integer' AND slot_minutes BETWEEN 5 AND 120 AND slot_minutes % 5 = 0
                ),
                effective_from DATE NOT NULL CHECK ({$date('effective_from')}),
                effective_to DATE NULL CHECK (effective_to IS NULL OR ({$date('effective_to')})),
                status VARCHAR(40) NOT NULL CHECK (typeof(status) = 'text' AND status IN ('active', 'inactive')),
                room_id INTEGER NULL,
                created_at DATETIME NULL,
                updated_at DATETIME NULL,
                deleted_at DATETIME NULL,
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id)
                    ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, dentist_id) REFERENCES dentists(clinic_id, id)
                    ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, branch_id, room_id) REFERENCES clinic_rooms(clinic_id, branch_id, id)
                    ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (clinic_id, id),
                CHECK (starts_at_local < ends_at_local),
                CHECK (effective_to IS NULL OR effective_to >= effective_from),
                CHECK (({$minutes('ends_at_local')} - {$minutes('starts_at_local')}) % slot_minutes = 0),
                CHECK (deleted_at IS NULL OR status = 'inactive')
            );
            CREATE INDEX dentist_schedules_branch_dentist ON dentist_schedules (clinic_id, branch_id, dentist_id);
            CREATE INDEX dentist_schedules_overlap ON dentist_schedules (dentist_id, weekday, status);

            CREATE TRIGGER dentist_schedules_overlap_insert BEFORE INSERT ON dentist_schedules
            WHEN {$overlap}
            BEGIN
                SELECT RAISE(ABORT, 'Dentist schedule overlaps another active period');
            END;

            CREATE TRIGGER dentist_schedules_guard_update BEFORE UPDATE ON dentist_schedules
            WHEN OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.branch_id IS NOT NEW.branch_id
                OR OLD.dentist_id IS NOT NEW.dentist_id OR OLD.weekday IS NOT NEW.weekday
                OR OLD.created_at IS NOT NEW.created_at
                OR (OLD.deleted_at IS NOT NULL AND NEW.status <> 'inactive')
            BEGIN
                SELECT RAISE(ABORT, 'Dentist schedule identity or restoration conflict');
            END;

            CREATE TRIGGER dentist_schedules_overlap_update BEFORE UPDATE ON dentist_schedules
            WHEN {$overlap}
            BEGIN
                SELECT RAISE(ABORT, 'Dentist schedule overlaps another active period');
            END;

            CREATE TRIGGER dentist_schedules_no_delete BEFORE DELETE ON dentist_schedules
            BEGIN
                SELECT RAISE(ABORT, 'Dentist schedules are retained');
            END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('dentist_schedules')->exists()) {
            throw new RuntimeException('Cannot drop retained dentist schedules.');
        }

        Schema::drop('dentist_schedules');
    }
};
