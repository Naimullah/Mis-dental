<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dental findings recorded during an examination (a tooth, or the whole mouth, with a reviewed finding code and a
 * severity). Times are UTC text `Y-m-d H:i:s`. A finding is fixed once recorded: clinic, branch, examination, patient,
 * tooth, code, creator and recording time never change. The only state change is recorded to withdrawn (a correction is
 * a withdrawal plus a new finding); a withdrawn row is frozen. Severity and notes may change only while recorded, and
 * only by the service while the examination is a draft (a trigger cannot read the examination without breaking table
 * rebuilds). No row is ever deleted and there is no soft delete (protected evidence). The notes are sensitive clinical
 * text and are never logged. The clinic, branch and patient of a finding must match its examination (composite keys).
 * This migration refuses PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Dental findings currently require SQLite.');
        }

        $stamp = static fn (string $c): string => "typeof({$c}) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', {$c}, '+0 seconds') IS {$c}";
        $changed = static fn (array $columns): string => implode(' OR ', array_map(static fn (string $c): string => "OLD.{$c} IS NOT NEW.{$c}", $columns));
        $identity = $changed(['id', 'clinic_id', 'branch_id', 'examination_id', 'patient_id', 'tooth_id', 'finding_code', 'recorded_at', 'created_by']);
        $all = $changed(['severity', 'notes', 'updated_at', 'withdrawn_at', 'withdrawn_by', 'status']);

        DB::unprepared(<<<SQL
            CREATE TABLE dental_findings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id INTEGER NOT NULL,
                examination_id INTEGER NOT NULL,
                patient_id INTEGER NOT NULL,
                tooth_id INTEGER NULL REFERENCES teeth(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                finding_code VARCHAR(40) NOT NULL REFERENCES finding_codes(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                severity VARCHAR(40) NOT NULL CHECK (typeof(severity) = 'text' AND severity IN ('mild', 'moderate', 'severe')),
                notes TEXT NULL CHECK (notes IS NULL OR (typeof(notes) = 'text' AND length(notes) BETWEEN 1 AND 2000 AND instr(notes, char(0)) = 0
                    AND length(trim(notes, char(9,10,11,12,13,32,160))) > 0)),
                recorded_at TEXT NOT NULL CHECK ({$stamp('recorded_at')}),
                status VARCHAR(40) NOT NULL CHECK (typeof(status) = 'text' AND status IN ('recorded', 'withdrawn')),
                created_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                updated_at TEXT NOT NULL CHECK ({$stamp('updated_at')}),
                withdrawn_at TEXT NULL CHECK (withdrawn_at IS NULL OR ({$stamp('withdrawn_at')})),
                withdrawn_by INTEGER NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, branch_id, examination_id) REFERENCES examinations(clinic_id, branch_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, patient_id, examination_id) REFERENCES examinations(clinic_id, patient_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (clinic_id, id),
                UNIQUE (clinic_id, examination_id, id),
                UNIQUE (clinic_id, patient_id, id),
                CHECK (
                    (status = 'recorded' AND withdrawn_at IS NULL AND withdrawn_by IS NULL)
                    OR (status = 'withdrawn' AND withdrawn_at IS NOT NULL AND withdrawn_by IS NOT NULL)
                )
            );
            CREATE INDEX dental_findings_clinic ON dental_findings (clinic_id);
            CREATE INDEX dental_findings_examination ON dental_findings (clinic_id, examination_id);
            CREATE INDEX dental_findings_patient ON dental_findings (clinic_id, patient_id);
            CREATE INDEX dental_findings_tooth ON dental_findings (tooth_id);
            CREATE INDEX dental_findings_branch_recorded ON dental_findings (clinic_id, branch_id, recorded_at);
            CREATE INDEX dental_findings_code ON dental_findings (finding_code);
            CREATE INDEX dental_findings_created_by ON dental_findings (created_by);
            CREATE INDEX dental_findings_withdrawn_by ON dental_findings (withdrawn_by);
            CREATE UNIQUE INDEX dental_findings_one_recorded ON dental_findings (examination_id, COALESCE(tooth_id, 0), finding_code) WHERE status = 'recorded';

            CREATE TRIGGER dental_findings_guard_insert BEFORE INSERT ON dental_findings
            WHEN NEW.status <> 'recorded'
            BEGIN SELECT RAISE(ABORT, 'A finding starts as recorded'); END;

            CREATE TRIGGER dental_findings_identity BEFORE UPDATE ON dental_findings
            WHEN {$identity}
            BEGIN SELECT RAISE(ABORT, 'Finding identity is fixed'); END;

            CREATE TRIGGER dental_findings_transition BEFORE UPDATE ON dental_findings
            WHEN OLD.status <> NEW.status AND NOT (OLD.status = 'recorded' AND NEW.status = 'withdrawn')
            BEGIN SELECT RAISE(ABORT, 'This finding status change is not allowed'); END;

            CREATE TRIGGER dental_findings_frozen BEFORE UPDATE ON dental_findings
            WHEN OLD.status = 'withdrawn' AND ({$all})
            BEGIN SELECT RAISE(ABORT, 'A withdrawn finding is retained unchanged'); END;

            CREATE TRIGGER dental_findings_no_delete BEFORE DELETE ON dental_findings
            BEGIN SELECT RAISE(ABORT, 'Findings are retained'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('dental_findings')->exists()) {
            throw new RuntimeException('Cannot drop retained dental findings.');
        }

        Schema::drop('dental_findings');
    }
};
