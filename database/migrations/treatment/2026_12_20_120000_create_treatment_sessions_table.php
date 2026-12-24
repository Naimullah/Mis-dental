<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Treatment sessions: one visit of a patient to a dentist at a branch, optionally for a treatment plan, an appointment
 * and a room, plus the append-only history of each session's state. Times are UTC text `Y-m-d H:i:s`. A session starts as
 * planned and moves only planned to in_progress or cancelled, in_progress to completed or cancelled, completed to signed;
 * signed and cancelled are final. The start and end times are set once, by the state change, and match the state; a
 * signature exists only on a signed session. The plan, appointment, dentist and room change only while planned; the
 * clinical notes (sensitive, never logged) change until signing. Clinic, branch, patient, creator and creation time never
 * change. The composite keys prove that every linked record belongs to the same clinic, that the plan and the patient
 * agree, and that plan, appointment and room sit at the session's branch. One non-cancelled session per appointment. No
 * row is ever deleted (protected evidence) and there is no soft delete. Rules that need the clock, the acting user or
 * other tables (plan, appointment and dentist state, who acts) live in the service. This migration refuses PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Treatment sessions currently require SQLite.');
        }

        $stamp = static fn (string $c): string => "typeof({$c}) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', {$c}, '+0 seconds') IS {$c}";
        $text = static fn (string $c, int $max): string => "typeof({$c}) = 'text' AND length({$c}) BETWEEN 1 AND {$max} AND instr({$c}, char(0)) = 0"
            ." AND length(trim({$c}, char(9,10,11,12,13,32,160))) > 0";
        $changed = static fn (array $columns): string => implode(' OR ', array_map(static fn (string $c): string => "OLD.{$c} IS NOT NEW.{$c}", $columns));
        $fixed = $changed(['id', 'clinic_id', 'branch_id', 'patient_id', 'created_by', 'created_at']);
        $links = $changed(['plan_id', 'appointment_id', 'dentist_id', 'room_id']);
        $move = static fn (string $from, string $to): string => "(($from = 'planned' AND $to IN ('in_progress', 'cancelled'))"
            ." OR ($from = 'in_progress' AND $to IN ('completed', 'cancelled'))"
            ." OR ($from = 'completed' AND $to = 'signed'))";

        DB::unprepared(<<<SQL
            CREATE TABLE treatment_sessions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id INTEGER NOT NULL,
                patient_id INTEGER NOT NULL,
                plan_id INTEGER NULL,
                appointment_id INTEGER NULL,
                dentist_id INTEGER NOT NULL,
                room_id INTEGER NULL,
                started_at TEXT NULL CHECK (started_at IS NULL OR ({$stamp('started_at')})),
                completed_at TEXT NULL CHECK (completed_at IS NULL OR ({$stamp('completed_at')})),
                status VARCHAR(40) NOT NULL CHECK (typeof(status) = 'text' AND status IN ('planned', 'in_progress', 'completed', 'signed', 'cancelled')),
                clinical_notes TEXT NULL CHECK (clinical_notes IS NULL OR ({$text('clinical_notes', 8000)})),
                created_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_at TEXT NOT NULL CHECK ({$stamp('created_at')}),
                updated_at TEXT NOT NULL CHECK ({$stamp('updated_at')}),
                signed_at TEXT NULL CHECK (signed_at IS NULL OR ({$stamp('signed_at')})),
                signed_by INTEGER NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, branch_id, plan_id) REFERENCES treatment_plans(clinic_id, branch_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, patient_id, plan_id) REFERENCES treatment_plans(clinic_id, patient_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, branch_id, appointment_id) REFERENCES appointments(clinic_id, branch_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, dentist_id) REFERENCES dentists(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, branch_id, room_id) REFERENCES clinic_rooms(clinic_id, branch_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (clinic_id, id),
                UNIQUE (clinic_id, branch_id, id),
                UNIQUE (clinic_id, patient_id, id),
                CHECK (
                    (status = 'planned' AND started_at IS NULL AND completed_at IS NULL)
                    OR (status = 'in_progress' AND started_at IS NOT NULL AND completed_at IS NULL)
                    OR (status IN ('completed', 'signed') AND started_at IS NOT NULL AND completed_at IS NOT NULL AND started_at <= completed_at)
                    OR (status = 'cancelled' AND completed_at IS NULL)
                ),
                CHECK (
                    (status = 'signed' AND signed_at IS NOT NULL AND signed_by IS NOT NULL)
                    OR (status <> 'signed' AND signed_at IS NULL AND signed_by IS NULL)
                )
            );
            CREATE INDEX treatment_sessions_clinic ON treatment_sessions (clinic_id);
            CREATE INDEX treatment_sessions_branch_started ON treatment_sessions (clinic_id, branch_id, started_at);
            CREATE INDEX treatment_sessions_branch_status ON treatment_sessions (clinic_id, branch_id, status);
            CREATE INDEX treatment_sessions_patient ON treatment_sessions (clinic_id, patient_id);
            CREATE INDEX treatment_sessions_plan ON treatment_sessions (clinic_id, plan_id);
            CREATE INDEX treatment_sessions_appointment ON treatment_sessions (clinic_id, appointment_id);
            CREATE INDEX treatment_sessions_dentist ON treatment_sessions (clinic_id, dentist_id);
            CREATE INDEX treatment_sessions_room ON treatment_sessions (clinic_id, room_id);
            CREATE INDEX treatment_sessions_created_by ON treatment_sessions (created_by);
            CREATE INDEX treatment_sessions_signed_by ON treatment_sessions (signed_by);
            CREATE UNIQUE INDEX treatment_sessions_one_per_appointment ON treatment_sessions (clinic_id, appointment_id)
                WHERE appointment_id IS NOT NULL AND status <> 'cancelled';

            CREATE TRIGGER treatment_sessions_guard_insert BEFORE INSERT ON treatment_sessions
            WHEN NEW.status <> 'planned'
            BEGIN SELECT RAISE(ABORT, 'A treatment session starts as planned'); END;

            CREATE TRIGGER treatment_sessions_fixed BEFORE UPDATE ON treatment_sessions
            WHEN {$fixed}
            BEGIN SELECT RAISE(ABORT, 'Treatment session identity is fixed'); END;

            CREATE TRIGGER treatment_sessions_links_locked BEFORE UPDATE ON treatment_sessions
            WHEN OLD.status <> 'planned' AND ({$links})
            BEGIN SELECT RAISE(ABORT, 'A treatment session plan, appointment, dentist and room change only while planned'); END;

            CREATE TRIGGER treatment_sessions_times_fixed BEFORE UPDATE ON treatment_sessions
            WHEN (OLD.started_at IS NOT NULL AND NEW.started_at IS NOT OLD.started_at)
                OR (OLD.completed_at IS NOT NULL AND NEW.completed_at IS NOT OLD.completed_at)
            BEGIN SELECT RAISE(ABORT, 'Treatment session times are set once'); END;

            CREATE TRIGGER treatment_sessions_transition BEFORE UPDATE ON treatment_sessions
            WHEN OLD.status <> NEW.status AND NOT {$move('OLD.status', 'NEW.status')}
            BEGIN SELECT RAISE(ABORT, 'This treatment session status change is not allowed'); END;

            CREATE TRIGGER treatment_sessions_final BEFORE UPDATE ON treatment_sessions
            WHEN OLD.status IN ('signed', 'cancelled')
            BEGIN SELECT RAISE(ABORT, 'A signed or cancelled treatment session is retained unchanged'); END;

            CREATE TRIGGER treatment_sessions_no_delete BEFORE DELETE ON treatment_sessions
            BEGIN SELECT RAISE(ABORT, 'Treatment sessions are retained'); END;

            CREATE TABLE treatment_session_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL,
                session_id INTEGER NOT NULL,
                from_status VARCHAR(40) NULL,
                to_status VARCHAR(40) NOT NULL,
                actor_id INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                occurred_at TEXT NOT NULL CHECK ({$stamp('occurred_at')}),
                FOREIGN KEY (clinic_id, session_id) REFERENCES treatment_sessions(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                CHECK (
                    (from_status IS NULL AND to_status = 'planned')
                    OR (from_status IS NOT NULL AND {$move('from_status', 'to_status')})
                )
            );
            CREATE INDEX treatment_session_events_session ON treatment_session_events (clinic_id, session_id, id);
            CREATE INDEX treatment_session_events_actor ON treatment_session_events (actor_id);

            CREATE TRIGGER treatment_session_events_chain BEFORE INSERT ON treatment_session_events
            WHEN COALESCE((SELECT to_status FROM treatment_session_events WHERE session_id = NEW.session_id ORDER BY id DESC LIMIT 1), '') IS NOT COALESCE(NEW.from_status, '')
            BEGIN SELECT RAISE(ABORT, 'Treatment session events follow one another'); END;
            CREATE TRIGGER treatment_session_events_no_update BEFORE UPDATE ON treatment_session_events
            BEGIN SELECT RAISE(ABORT, 'Treatment session events are never changed'); END;
            CREATE TRIGGER treatment_session_events_no_delete BEFORE DELETE ON treatment_session_events
            BEGIN SELECT RAISE(ABORT, 'Treatment session events are retained'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('treatment_sessions')->exists() || DB::table('treatment_session_events')->exists()) {
            throw new RuntimeException('Cannot drop retained treatment sessions.');
        }

        Schema::drop('treatment_session_events');
        Schema::drop('treatment_sessions');
    }
};
