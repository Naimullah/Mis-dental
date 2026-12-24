<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dental examinations of a patient at a branch (the clinical record) and the append-only history of their signed text.
 * Times are UTC text `Y-m-d H:i:s` (SQLite has no TIMESTAMPTZ). An examination starts as a draft; signing and amending
 * are the only state changes (draft, signed, amended; amended may be amended again). Clinic, branch, patient, creator
 * and creation time never change; once signed, the signature, text, dentist, appointment link and examination time
 * change only by amending. No row is ever deleted and there is no soft delete (protected evidence). The two texts are
 * clinical and sensitive: nothing here is logged. Every signed or amended text is also kept in
 * `examination_note_versions`, which refuses changes and deletes. Rules that read other tables (patient access,
 * dentist assignment, appointment match, the clock) live in the service, because triggers that read other tables break
 * their rebuilds. This migration refuses PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Examinations currently require SQLite.');
        }

        $stamp = static fn (string $c): string => "typeof({$c}) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', {$c}, '+0 seconds') IS {$c}";
        $text = static fn (string $c, int $max): string => "typeof({$c}) = 'text' AND length({$c}) BETWEEN 1 AND {$max} AND instr({$c}, char(0)) = 0"
            ." AND length(trim({$c}, char(9,10,11,12,13,32,160))) > 0";
        $changed = static fn (array $columns): string => implode(' OR ', array_map(static fn (string $c): string => "OLD.{$c} IS NOT NEW.{$c}", $columns));
        $identity = $changed(['id', 'clinic_id', 'branch_id', 'patient_id', 'created_by', 'created_at']);
        $business = $changed(['dentist_id', 'appointment_id', 'chief_complaint', 'clinical_notes', 'examined_at', 'authored_locale_code']);
        $signature = $changed(['signed_at', 'signed_by']);

        DB::unprepared(<<<SQL
            CREATE TABLE examinations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id INTEGER NOT NULL,
                patient_id INTEGER NOT NULL,
                appointment_id INTEGER NULL,
                dentist_id INTEGER NOT NULL,
                chief_complaint TEXT NOT NULL CHECK ({$text('chief_complaint', 2000)}),
                clinical_notes TEXT NOT NULL CHECK ({$text('clinical_notes', 8000)}),
                examined_at TEXT NOT NULL CHECK ({$stamp('examined_at')}),
                status VARCHAR(40) NOT NULL CHECK (typeof(status) = 'text' AND status IN ('draft', 'signed', 'amended')),
                authored_locale_code VARCHAR(20) NULL REFERENCES locales(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_at TEXT NOT NULL CHECK ({$stamp('created_at')}),
                updated_at TEXT NOT NULL CHECK ({$stamp('updated_at')}),
                signed_at TEXT NULL CHECK (signed_at IS NULL OR ({$stamp('signed_at')})),
                signed_by INTEGER NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, branch_id, appointment_id) REFERENCES appointments(clinic_id, branch_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, dentist_id) REFERENCES dentists(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (clinic_id, id),
                UNIQUE (clinic_id, branch_id, id),
                UNIQUE (clinic_id, patient_id, id),
                CHECK (
                    (status = 'draft' AND signed_at IS NULL AND signed_by IS NULL)
                    OR (status <> 'draft' AND signed_at IS NOT NULL AND signed_by IS NOT NULL)
                )
            );
            CREATE INDEX examinations_branch_examined ON examinations (clinic_id, branch_id, examined_at);
            CREATE INDEX examinations_branch ON examinations (clinic_id, branch_id);
            CREATE INDEX examinations_patient ON examinations (clinic_id, patient_id);
            CREATE INDEX examinations_dentist ON examinations (clinic_id, dentist_id);
            CREATE INDEX examinations_locale ON examinations (authored_locale_code);
            CREATE INDEX examinations_created_by ON examinations (created_by);
            CREATE INDEX examinations_signed_by ON examinations (signed_by);
            CREATE UNIQUE INDEX examinations_one_per_appointment ON examinations (clinic_id, appointment_id) WHERE appointment_id IS NOT NULL;

            CREATE TRIGGER examinations_guard_insert BEFORE INSERT ON examinations
            WHEN NEW.status <> 'draft'
            BEGIN SELECT RAISE(ABORT, 'An examination starts as a draft'); END;

            CREATE TRIGGER examinations_identity BEFORE UPDATE ON examinations
            WHEN {$identity}
            BEGIN SELECT RAISE(ABORT, 'Examination identity is fixed'); END;

            CREATE TRIGGER examinations_transition BEFORE UPDATE ON examinations
            WHEN OLD.status <> NEW.status AND NOT (
                (OLD.status = 'draft' AND NEW.status = 'signed') OR (OLD.status = 'signed' AND NEW.status = 'amended')
            )
            BEGIN SELECT RAISE(ABORT, 'This examination status change is not allowed'); END;

            CREATE TRIGGER examinations_signature BEFORE UPDATE ON examinations
            WHEN OLD.status <> 'draft' AND ({$signature})
            BEGIN SELECT RAISE(ABORT, 'The signature of an examination is fixed'); END;

            CREATE TRIGGER examinations_frozen BEFORE UPDATE ON examinations
            WHEN OLD.status IN ('signed', 'amended') AND NEW.status <> 'amended' AND ({$business})
            BEGIN SELECT RAISE(ABORT, 'A signed examination changes only by amending'); END;

            CREATE TRIGGER examinations_no_delete BEFORE DELETE ON examinations
            BEGIN SELECT RAISE(ABORT, 'Examinations are retained'); END;

            CREATE TABLE examination_note_versions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL,
                examination_id INTEGER NOT NULL,
                version_no INTEGER NOT NULL CHECK (typeof(version_no) = 'integer' AND version_no >= 1),
                status VARCHAR(40) NOT NULL CHECK (typeof(status) = 'text' AND status IN ('signed', 'amended')),
                dentist_id INTEGER NOT NULL,
                chief_complaint TEXT NOT NULL CHECK ({$text('chief_complaint', 2000)}),
                clinical_notes TEXT NOT NULL CHECK ({$text('clinical_notes', 8000)}),
                examined_at TEXT NOT NULL CHECK ({$stamp('examined_at')}),
                authored_locale_code VARCHAR(20) NULL REFERENCES locales(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                saved_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                saved_at TEXT NOT NULL CHECK ({$stamp('saved_at')}),
                FOREIGN KEY (clinic_id, examination_id) REFERENCES examinations(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, dentist_id) REFERENCES dentists(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (examination_id, version_no),
                CHECK ((version_no = 1 AND status = 'signed') OR (version_no > 1 AND status = 'amended'))
            );
            CREATE INDEX examination_note_versions_clinic ON examination_note_versions (clinic_id, examination_id);
            CREATE INDEX examination_note_versions_dentist ON examination_note_versions (clinic_id, dentist_id);
            CREATE INDEX examination_note_versions_saved_by ON examination_note_versions (saved_by);
            CREATE INDEX examination_note_versions_locale ON examination_note_versions (authored_locale_code);

            CREATE TRIGGER examination_note_versions_next BEFORE INSERT ON examination_note_versions
            WHEN NEW.version_no <> COALESCE((SELECT MAX(version_no) FROM examination_note_versions WHERE examination_id = NEW.examination_id), 0) + 1
            BEGIN SELECT RAISE(ABORT, 'Note versions are numbered in order'); END;
            CREATE TRIGGER examination_note_versions_no_update BEFORE UPDATE ON examination_note_versions
            BEGIN SELECT RAISE(ABORT, 'Note versions are never changed'); END;
            CREATE TRIGGER examination_note_versions_no_delete BEFORE DELETE ON examination_note_versions
            BEGIN SELECT RAISE(ABORT, 'Note versions are retained'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('examinations')->exists() || DB::table('examination_note_versions')->exists()) {
            throw new RuntimeException('Cannot drop retained examinations.');
        }

        Schema::drop('examination_note_versions');
        Schema::drop('examinations');
    }
};
