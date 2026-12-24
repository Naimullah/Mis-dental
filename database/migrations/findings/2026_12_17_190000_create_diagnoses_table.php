<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clinical diagnoses of a patient at a branch (optionally tied to an examination) and the append-only history of their
 * state. Times are UTC text `Y-m-d H:i:s`. A diagnosis is recorded as provisional and may then be confirmed, resolved or
 * marked entered in error along the allowed moves only (provisional to confirmed, resolved or entered_in_error;
 * confirmed to resolved or entered_in_error; resolved to entered_in_error); entered_in_error is final. Its content
 * (clinic, branch, patient, examination, dentist, tooth, code, text, language, creator, creation time) never changes:
 * a wrong diagnosis is marked entered in error and a new one is recorded. No row is ever deleted and there is no soft
 * delete (protected evidence). The code and the text are sensitive clinical data and are never logged. Rules that read
 * other tables (patient access, dentist assignment, the acting dentist, reviewed code, the clock) live in the service,
 * because triggers that read other tables break their rebuilds. This migration refuses PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Diagnoses currently require SQLite.');
        }

        $stamp = static fn (string $c): string => "typeof({$c}) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', {$c}, '+0 seconds') IS {$c}";
        $changed = static fn (array $columns): string => implode(' OR ', array_map(static fn (string $c): string => "OLD.{$c} IS NOT NEW.{$c}", $columns));
        $content = $changed(['id', 'clinic_id', 'branch_id', 'patient_id', 'examination_id', 'dentist_id', 'tooth_id', 'diagnosis_code',
            'diagnosis_text', 'authored_locale_code', 'created_by', 'created_at']);
        $move = static fn (string $from, string $to): string => "(($from = 'provisional' AND $to IN ('confirmed', 'resolved', 'entered_in_error'))"
            ." OR ($from = 'confirmed' AND $to IN ('resolved', 'entered_in_error')) OR ($from = 'resolved' AND $to = 'entered_in_error'))";

        DB::unprepared(<<<SQL
            CREATE TABLE diagnoses (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id INTEGER NOT NULL,
                patient_id INTEGER NOT NULL,
                examination_id INTEGER NULL,
                dentist_id INTEGER NOT NULL,
                tooth_id INTEGER NULL REFERENCES teeth(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                diagnosis_code VARCHAR(40) NOT NULL REFERENCES diagnosis_codes(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                diagnosis_text TEXT NOT NULL CHECK (typeof(diagnosis_text) = 'text' AND length(diagnosis_text) BETWEEN 1 AND 2000
                    AND instr(diagnosis_text, char(0)) = 0 AND length(trim(diagnosis_text, char(9,10,11,12,13,32,160))) > 0),
                status VARCHAR(40) NOT NULL CHECK (typeof(status) = 'text' AND status IN ('provisional', 'confirmed', 'resolved', 'entered_in_error')),
                authored_locale_code VARCHAR(20) NULL REFERENCES locales(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_at TEXT NOT NULL CHECK ({$stamp('created_at')}),
                updated_at TEXT NOT NULL CHECK ({$stamp('updated_at')}),
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, branch_id, examination_id) REFERENCES examinations(clinic_id, branch_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, patient_id, examination_id) REFERENCES examinations(clinic_id, patient_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, dentist_id) REFERENCES dentists(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (clinic_id, id),
                UNIQUE (clinic_id, patient_id, id),
                UNIQUE (clinic_id, branch_id, id)
            );
            CREATE INDEX diagnoses_clinic ON diagnoses (clinic_id);
            CREATE INDEX diagnoses_patient ON diagnoses (clinic_id, patient_id);
            CREATE INDEX diagnoses_examination ON diagnoses (clinic_id, examination_id);
            CREATE INDEX diagnoses_dentist ON diagnoses (clinic_id, dentist_id);
            CREATE INDEX diagnoses_tooth ON diagnoses (tooth_id);
            CREATE INDEX diagnoses_branch_created ON diagnoses (clinic_id, branch_id, created_at);
            CREATE INDEX diagnoses_code ON diagnoses (diagnosis_code);
            CREATE INDEX diagnoses_locale ON diagnoses (authored_locale_code);
            CREATE INDEX diagnoses_created_by ON diagnoses (created_by);
            CREATE UNIQUE INDEX diagnoses_one_open ON diagnoses (clinic_id, patient_id, COALESCE(tooth_id, 0), diagnosis_code)
                WHERE status IN ('provisional', 'confirmed');

            CREATE TRIGGER diagnoses_guard_insert BEFORE INSERT ON diagnoses
            WHEN NEW.status <> 'provisional'
            BEGIN SELECT RAISE(ABORT, 'A diagnosis starts as provisional'); END;

            CREATE TRIGGER diagnoses_content_fixed BEFORE UPDATE ON diagnoses
            WHEN {$content}
            BEGIN SELECT RAISE(ABORT, 'Diagnosis content is fixed'); END;

            CREATE TRIGGER diagnoses_transition BEFORE UPDATE ON diagnoses
            WHEN OLD.status <> NEW.status AND NOT {$move('OLD.status', 'NEW.status')}
            BEGIN SELECT RAISE(ABORT, 'This diagnosis status change is not allowed'); END;

            CREATE TRIGGER diagnoses_final BEFORE UPDATE ON diagnoses
            WHEN OLD.status = 'entered_in_error'
            BEGIN SELECT RAISE(ABORT, 'A diagnosis entered in error is retained unchanged'); END;

            CREATE TRIGGER diagnoses_no_delete BEFORE DELETE ON diagnoses
            BEGIN SELECT RAISE(ABORT, 'Diagnoses are retained'); END;

            CREATE TABLE diagnosis_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL,
                diagnosis_id INTEGER NOT NULL,
                from_status VARCHAR(40) NULL,
                to_status VARCHAR(40) NOT NULL,
                actor_id INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                occurred_at TEXT NOT NULL CHECK ({$stamp('occurred_at')}),
                FOREIGN KEY (clinic_id, diagnosis_id) REFERENCES diagnoses(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                CHECK (
                    (from_status IS NULL AND to_status = 'provisional')
                    OR (from_status IS NOT NULL AND {$move('from_status', 'to_status')})
                )
            );
            CREATE INDEX diagnosis_events_diagnosis ON diagnosis_events (clinic_id, diagnosis_id, id);
            CREATE INDEX diagnosis_events_actor ON diagnosis_events (actor_id);

            CREATE TRIGGER diagnosis_events_chain BEFORE INSERT ON diagnosis_events
            WHEN COALESCE((SELECT to_status FROM diagnosis_events WHERE diagnosis_id = NEW.diagnosis_id ORDER BY id DESC LIMIT 1), '') IS NOT COALESCE(NEW.from_status, '')
            BEGIN SELECT RAISE(ABORT, 'Diagnosis events follow one another'); END;
            CREATE TRIGGER diagnosis_events_no_update BEFORE UPDATE ON diagnosis_events
            BEGIN SELECT RAISE(ABORT, 'Diagnosis events are never changed'); END;
            CREATE TRIGGER diagnosis_events_no_delete BEFORE DELETE ON diagnosis_events
            BEGIN SELECT RAISE(ABORT, 'Diagnosis events are retained'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('diagnoses')->exists() || DB::table('diagnosis_events')->exists()) {
            throw new RuntimeException('Cannot drop retained diagnoses.');
        }

        Schema::drop('diagnosis_events');
        Schema::drop('diagnoses');
    }
};
