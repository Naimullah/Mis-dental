<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The status history of appointments: one row for every booking and every state change, append-only. Rows can never be
 * updated or deleted (a wrong move is corrected by a later event, never by editing history), and the keys are
 * restrictive. A row must continue the appointment's chain: its previous status is the new status of the appointment's
 * last event (empty for the first), its new status equals the appointment's current status (the service writes the
 * event right after the change, in the same transaction), and the move is one the appointment allows. A first event
 * starts at pending, confirmed or arrived; appointments that already exist when this table is created get one baseline
 * event with the marker note below, because their earlier history was never recorded. Times are UTC text
 * `Y-m-d H:i:s`. The note is private (shown only with the reason permission) and never audited. This migration refuses
 * PostgreSQL, like the appointments table it depends on.
 */
return new class extends Migration
{
    private const BASELINE = 'Baseline before event recording';

    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Appointment events currently require SQLite.');
        }

        $stamp = "typeof(occurred_at) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', occurred_at, '+0 seconds') IS occurred_at";
        $states = "'pending', 'confirmed', 'arrived', 'in_treatment', 'completed', 'cancelled', 'no_show', 'expired'";
        $baseline = self::BASELINE;
        $pairs = "(NEW.previous_status = 'pending' AND NEW.new_status IN ('confirmed', 'cancelled', 'expired'))
            OR (NEW.previous_status = 'confirmed' AND NEW.new_status IN ('arrived', 'cancelled', 'no_show'))
            OR (NEW.previous_status = 'arrived' AND NEW.new_status IN ('in_treatment', 'cancelled'))
            OR (NEW.previous_status = 'in_treatment' AND NEW.new_status = 'completed')";

        DB::unprepared(<<<SQL
            CREATE TABLE appointment_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id INTEGER NOT NULL,
                appointment_id INTEGER NOT NULL,
                previous_status VARCHAR(40) NULL CHECK (previous_status IS NULL OR (typeof(previous_status) = 'text' AND previous_status IN ({$states}))),
                new_status VARCHAR(40) NOT NULL CHECK (typeof(new_status) = 'text' AND new_status IN ({$states})),
                actor_user_id INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                occurred_at TEXT NOT NULL CHECK ({$stamp}),
                note TEXT NULL CHECK (
                    note IS NULL OR (typeof(note) = 'text' AND length(note) BETWEEN 1 AND 500 AND instr(note, char(0)) = 0)
                ),
                FOREIGN KEY (clinic_id, branch_id, appointment_id) REFERENCES appointments(clinic_id, branch_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                CHECK (previous_status IS NOT new_status),
                CHECK (previous_status IS NOT NULL OR new_status IN ('pending', 'confirmed', 'arrived') OR note = '{$baseline}')
            );
            CREATE INDEX appointment_events_clinic ON appointment_events (clinic_id);
            CREATE INDEX appointment_events_appointment ON appointment_events (clinic_id, appointment_id, occurred_at);
            CREATE INDEX appointment_events_actor ON appointment_events (actor_user_id);
            CREATE INDEX appointment_events_branch_time ON appointment_events (clinic_id, branch_id, occurred_at);

            CREATE TRIGGER appointment_events_chain BEFORE INSERT ON appointment_events
            WHEN NEW.previous_status IS NOT (
                SELECT e.new_status FROM appointment_events e WHERE e.appointment_id = NEW.appointment_id ORDER BY e.id DESC LIMIT 1
            )
            BEGIN SELECT RAISE(ABORT, 'Appointment event does not continue the appointment history'); END;
            CREATE TRIGGER appointment_events_current BEFORE INSERT ON appointment_events
            WHEN NEW.new_status IS NOT (SELECT a.status FROM appointments a WHERE a.id = NEW.appointment_id)
            BEGIN SELECT RAISE(ABORT, 'Appointment event does not match the appointment status'); END;
            CREATE TRIGGER appointment_events_move BEFORE INSERT ON appointment_events
            WHEN NEW.previous_status IS NOT NULL AND NOT ({$pairs})
            BEGIN SELECT RAISE(ABORT, 'Appointment event is not an allowed status change'); END;
            CREATE TRIGGER appointment_events_no_update BEFORE UPDATE ON appointment_events
            BEGIN SELECT RAISE(ABORT, 'Appointment events are append-only'); END;
            CREATE TRIGGER appointment_events_no_delete BEFORE DELETE ON appointment_events
            BEGIN SELECT RAISE(ABORT, 'Appointment events are retained'); END;
            SQL);

        // Appointments that already exist have no recorded history: give each one baseline event.
        DB::unprepared(<<<SQL
            INSERT INTO appointment_events (clinic_id, branch_id, appointment_id, previous_status, new_status, actor_user_id, occurred_at, note)
            SELECT clinic_id, branch_id, id, NULL, status, created_by, strftime('%Y-%m-%d %H:%M:%S', updated_at), '{$baseline}'
            FROM appointments ORDER BY id
            SQL);
    }

    public function down(): void
    {
        if (DB::table('appointment_events')->exists()) {
            throw new RuntimeException('Cannot drop retained appointment events.');
        }

        Schema::drop('appointment_events');
    }
};
