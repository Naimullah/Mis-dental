<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Treatment plans of a patient, made at a branch by a primary dentist, and the append-only history of their state.
 * Times are UTC text `Y-m-d H:i:s`; the plan date is a calendar date `Y-m-d`. A plan starts as a draft and moves only
 * along the approved path: draft to proposed or cancelled; proposed to accepted, rejected or cancelled; accepted to
 * in_progress, cancelled or superseded; in_progress to completed, cancelled or superseded. Completed, rejected,
 * cancelled and superseded are final. Dentist, date, notes and consent change only while the plan is a draft; an accepted
 * plan changes by a new version (a new draft whose supersedes_plan_id names it), and it becomes superseded only once
 * that version is accepted. Clinic, branch, patient, plan number, supersedes link, creator and creation time never
 * change. Consent is empty only while draft (or cancelled from draft). No row is ever deleted (protected evidence) and
 * there is no soft delete. Notes are sensitive clinical text and are never logged. Rules that read other tables
 * (patient access, consent given and of a treatment type, dentist assignment, the acting dentist, the clock) live in the
 * service, because triggers that read other tables break their rebuilds. It also adds the unique index on
 * patient_consents that lets the plan's composite key prove the consent belongs to the same patient. This migration
 * refuses PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Treatment plans currently require SQLite.');
        }

        $stamp = static fn (string $c): string => "typeof({$c}) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', {$c}, '+0 seconds') IS {$c}";
        $changed = static fn (array $columns): string => implode(' OR ', array_map(static fn (string $c): string => "OLD.{$c} IS NOT NEW.{$c}", $columns));
        $fixed = $changed(['id', 'clinic_id', 'branch_id', 'patient_id', 'plan_no', 'supersedes_plan_id', 'created_by', 'created_at']);
        $draftOnly = $changed(['primary_dentist_id', 'plan_date', 'notes', 'consent_id']);
        $move = static fn (string $from, string $to): string => "(($from = 'draft' AND $to IN ('proposed', 'cancelled'))"
            ." OR ($from = 'proposed' AND $to IN ('accepted', 'rejected', 'cancelled'))"
            ." OR ($from = 'accepted' AND $to IN ('in_progress', 'cancelled', 'superseded'))"
            ." OR ($from = 'in_progress' AND $to IN ('completed', 'cancelled', 'superseded')))";

        DB::unprepared(<<<SQL
            CREATE UNIQUE INDEX patient_consents_clinic_patient_id ON patient_consents (clinic_id, patient_id, id);

            CREATE TABLE treatment_plans (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id INTEGER NOT NULL,
                patient_id INTEGER NOT NULL,
                primary_dentist_id INTEGER NOT NULL,
                plan_no VARCHAR(40) NOT NULL CHECK (typeof(plan_no) = 'text' AND length(plan_no) BETWEEN 1 AND 40
                    AND plan_no NOT GLOB '*[^A-Z0-9-]*'),
                plan_date TEXT NOT NULL CHECK (typeof(plan_date) = 'text' AND date(plan_date) IS plan_date),
                status VARCHAR(40) NOT NULL CHECK (typeof(status) = 'text' AND status IN
                    ('draft', 'proposed', 'accepted', 'in_progress', 'completed', 'rejected', 'cancelled', 'superseded')),
                notes TEXT NULL CHECK (notes IS NULL OR (typeof(notes) = 'text' AND length(notes) BETWEEN 1 AND 2000
                    AND instr(notes, char(0)) = 0 AND length(trim(notes, char(9,10,11,12,13,32,160))) > 0)),
                consent_id INTEGER NULL,
                supersedes_plan_id INTEGER NULL,
                created_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_at TEXT NOT NULL CHECK ({$stamp('created_at')}),
                updated_at TEXT NOT NULL CHECK ({$stamp('updated_at')}),
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, primary_dentist_id) REFERENCES dentists(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, patient_id, consent_id) REFERENCES patient_consents(clinic_id, patient_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, patient_id, supersedes_plan_id) REFERENCES treatment_plans(clinic_id, patient_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (clinic_id, plan_no),
                UNIQUE (clinic_id, id),
                UNIQUE (clinic_id, patient_id, id),
                UNIQUE (clinic_id, branch_id, id),
                UNIQUE (supersedes_plan_id),
                CHECK (supersedes_plan_id IS NULL OR supersedes_plan_id <> id),
                CHECK (status IN ('draft', 'cancelled') OR consent_id IS NOT NULL)
            );
            CREATE INDEX treatment_plans_clinic ON treatment_plans (clinic_id);
            CREATE INDEX treatment_plans_patient ON treatment_plans (clinic_id, patient_id);
            CREATE INDEX treatment_plans_dentist ON treatment_plans (clinic_id, primary_dentist_id);
            CREATE INDEX treatment_plans_consent ON treatment_plans (clinic_id, consent_id);
            CREATE INDEX treatment_plans_branch_date ON treatment_plans (clinic_id, branch_id, plan_date);
            CREATE INDEX treatment_plans_created_by ON treatment_plans (created_by);

            CREATE TRIGGER treatment_plans_guard_insert BEFORE INSERT ON treatment_plans
            WHEN NEW.status <> 'draft'
            BEGIN SELECT RAISE(ABORT, 'A treatment plan starts as a draft'); END;

            CREATE TRIGGER treatment_plans_new_version BEFORE INSERT ON treatment_plans
            WHEN NEW.supersedes_plan_id IS NOT NULL AND NOT EXISTS (
                SELECT 1 FROM treatment_plans WHERE id = NEW.supersedes_plan_id AND status IN ('accepted', 'in_progress'))
            BEGIN SELECT RAISE(ABORT, 'Only an accepted or running plan can have a new version'); END;

            CREATE TRIGGER treatment_plans_content_fixed BEFORE UPDATE ON treatment_plans
            WHEN {$fixed}
            BEGIN SELECT RAISE(ABORT, 'Treatment plan identity is fixed'); END;

            CREATE TRIGGER treatment_plans_draft_only BEFORE UPDATE ON treatment_plans
            WHEN OLD.status <> 'draft' AND ({$draftOnly})
            BEGIN SELECT RAISE(ABORT, 'Only a draft treatment plan can be edited'); END;

            CREATE TRIGGER treatment_plans_transition BEFORE UPDATE ON treatment_plans
            WHEN OLD.status <> NEW.status AND NOT {$move('OLD.status', 'NEW.status')}
            BEGIN SELECT RAISE(ABORT, 'This treatment plan status change is not allowed'); END;

            CREATE TRIGGER treatment_plans_superseded_by_version BEFORE UPDATE ON treatment_plans
            WHEN NEW.status = 'superseded' AND OLD.status <> 'superseded' AND NOT EXISTS (
                SELECT 1 FROM treatment_plans WHERE supersedes_plan_id = OLD.id AND status IN ('accepted', 'in_progress', 'completed'))
            BEGIN SELECT RAISE(ABORT, 'A plan is superseded only by an accepted new version'); END;

            CREATE TRIGGER treatment_plans_final BEFORE UPDATE ON treatment_plans
            WHEN OLD.status IN ('completed', 'rejected', 'cancelled', 'superseded')
            BEGIN SELECT RAISE(ABORT, 'A finished treatment plan is retained unchanged'); END;

            CREATE TRIGGER treatment_plans_no_delete BEFORE DELETE ON treatment_plans
            BEGIN SELECT RAISE(ABORT, 'Treatment plans are retained'); END;

            CREATE TABLE treatment_plan_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL,
                plan_id INTEGER NOT NULL,
                from_status VARCHAR(40) NULL,
                to_status VARCHAR(40) NOT NULL,
                actor_id INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                occurred_at TEXT NOT NULL CHECK ({$stamp('occurred_at')}),
                FOREIGN KEY (clinic_id, plan_id) REFERENCES treatment_plans(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                CHECK (
                    (from_status IS NULL AND to_status = 'draft')
                    OR (from_status IS NOT NULL AND {$move('from_status', 'to_status')})
                )
            );
            CREATE INDEX treatment_plan_events_plan ON treatment_plan_events (clinic_id, plan_id, id);
            CREATE INDEX treatment_plan_events_actor ON treatment_plan_events (actor_id);

            CREATE TRIGGER treatment_plan_events_chain BEFORE INSERT ON treatment_plan_events
            WHEN COALESCE((SELECT to_status FROM treatment_plan_events WHERE plan_id = NEW.plan_id ORDER BY id DESC LIMIT 1), '') IS NOT COALESCE(NEW.from_status, '')
            BEGIN SELECT RAISE(ABORT, 'Treatment plan events follow one another'); END;
            CREATE TRIGGER treatment_plan_events_no_update BEFORE UPDATE ON treatment_plan_events
            BEGIN SELECT RAISE(ABORT, 'Treatment plan events are never changed'); END;
            CREATE TRIGGER treatment_plan_events_no_delete BEFORE DELETE ON treatment_plan_events
            BEGIN SELECT RAISE(ABORT, 'Treatment plan events are retained'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('treatment_plans')->exists() || DB::table('treatment_plan_events')->exists()) {
            throw new RuntimeException('Cannot drop retained treatment plans.');
        }

        Schema::drop('treatment_plan_events');
        Schema::drop('treatment_plans');
        DB::unprepared('DROP INDEX patient_consents_clinic_patient_id');
    }
};
