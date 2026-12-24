<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Session procedures: one clinical service performed in a treatment session, with the fee actually charged, and the
 * append-only history of each procedure's state. Times are UTC text `Y-m-d H:i:s`; money is NUMERIC(19,4) with no more
 * decimals than its currency. A procedure starts planned and moves only planned to performed or entered_in_error,
 * performed to signed or entered_in_error, signed to entered_in_error (a void, only while the session is not signed);
 * entered_in_error is final and the row is kept. The service, fee, currency and plan item change only while planned; the
 * performed time is set again once, when the procedure is performed, then fixed; the notes (sensitive, never logged)
 * change until signing. A signature exists on a signed procedure (and stays on a voided one that had it). A procedure is
 * added only to a planned or in-progress session, performed only in an in-progress session, and frozen once its session
 * is signed or cancelled. A plan item must belong to the session's own plan and patient, be accepted, and match the
 * service and currency; a session uses one currency; the fee follows the currency's decimals. A session cannot be
 * completed with a planned procedure, signed with a performed unsigned one, or cancelled with a live one. No row is
 * ever deleted (protected evidence) and there is no soft delete. Rules that need the clock, the acting user or other
 * tables (service and currency activity, who acts) live in the service. This migration refuses PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Session procedures currently require SQLite.');
        }

        $stamp = static fn (string $c): string => "typeof({$c}) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', {$c}, '+0 seconds') IS {$c}";
        $text = static fn (string $c, int $max): string => "typeof({$c}) = 'text' AND length({$c}) BETWEEN 1 AND {$max} AND instr({$c}, char(0)) = 0"
            ." AND length(trim({$c}, char(9,10,11,12,13,32,160))) > 0";
        $changed = static fn (array $columns): string => implode(' OR ', array_map(static fn (string $c): string => "OLD.{$c} IS NOT NEW.{$c}", $columns));
        $fixed = $changed(['id', 'clinic_id', 'session_id', 'created_by', 'created_at']);
        $content = $changed(['plan_item_id', 'clinic_service_id', 'actual_fee', 'currency_code']);
        $move = static fn (string $from, string $to): string => "(($from = 'planned' AND $to IN ('performed', 'entered_in_error'))"
            ." OR ($from = 'performed' AND $to IN ('signed', 'entered_in_error'))"
            ." OR ($from = 'signed' AND $to = 'entered_in_error'))";
        $session = static fn (string $ref, string $col): string => "(SELECT {$col} FROM treatment_sessions WHERE id = {$ref}.session_id)";
        $decimals = 'round(NEW.actual_fee, (SELECT minor_units FROM currencies WHERE code = NEW.currency_code)) IS NOT NEW.actual_fee';
        $otherCurrency = 'EXISTS (SELECT 1 FROM session_procedures WHERE session_id = NEW.session_id AND id IS NOT NEW.id'
            ." AND status <> 'entered_in_error' AND currency_code <> NEW.currency_code)";
        $badItem = 'NEW.plan_item_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM treatment_plan_items i JOIN treatment_sessions s ON s.id = NEW.session_id'
            .' WHERE i.id = NEW.plan_item_id AND i.clinic_id = NEW.clinic_id AND i.plan_id = s.plan_id AND i.patient_id = s.patient_id'
            ." AND i.status = 'accepted' AND i.clinic_service_id = NEW.clinic_service_id AND i.currency_code = NEW.currency_code)";

        DB::unprepared(<<<SQL
            CREATE TABLE session_procedures (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                session_id INTEGER NOT NULL,
                plan_item_id INTEGER NULL,
                clinic_service_id INTEGER NOT NULL,
                actual_fee NUMERIC(19,4) NOT NULL CHECK (typeof(actual_fee) IN ('integer', 'real')
                    AND actual_fee >= 0 AND actual_fee <= 99999999999.9999),
                currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                performed_at TEXT NOT NULL CHECK ({$stamp('performed_at')}),
                status VARCHAR(40) NOT NULL CHECK (typeof(status) = 'text' AND status IN ('planned', 'performed', 'signed', 'entered_in_error')),
                notes TEXT NULL CHECK (notes IS NULL OR ({$text('notes', 8000)})),
                created_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_at TEXT NOT NULL CHECK ({$stamp('created_at')}),
                updated_at TEXT NOT NULL CHECK ({$stamp('updated_at')}),
                signed_at TEXT NULL CHECK (signed_at IS NULL OR ({$stamp('signed_at')})),
                signed_by INTEGER NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, session_id) REFERENCES treatment_sessions(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, plan_item_id) REFERENCES treatment_plan_items(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, clinic_service_id) REFERENCES clinic_services(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (clinic_id, id),
                UNIQUE (clinic_id, session_id, id),
                CHECK (
                    (status IN ('planned', 'performed') AND signed_at IS NULL AND signed_by IS NULL)
                    OR (status = 'signed' AND signed_at IS NOT NULL AND signed_by IS NOT NULL)
                    OR (status = 'entered_in_error' AND ((signed_at IS NULL AND signed_by IS NULL) OR (signed_at IS NOT NULL AND signed_by IS NOT NULL)))
                )
            );
            CREATE INDEX session_procedures_clinic ON session_procedures (clinic_id);
            CREATE INDEX session_procedures_session ON session_procedures (clinic_id, session_id, id);
            CREATE INDEX session_procedures_plan_item ON session_procedures (clinic_id, plan_item_id);
            CREATE INDEX session_procedures_service ON session_procedures (clinic_id, clinic_service_id);
            CREATE INDEX session_procedures_currency ON session_procedures (currency_code);
            CREATE INDEX session_procedures_created_by ON session_procedures (created_by);
            CREATE INDEX session_procedures_signed_by ON session_procedures (signed_by);

            CREATE TRIGGER session_procedures_guard_insert BEFORE INSERT ON session_procedures
            WHEN NEW.status <> 'planned'
            BEGIN SELECT RAISE(ABORT, 'A session procedure starts as planned'); END;

            CREATE TRIGGER session_procedures_session_open BEFORE INSERT ON session_procedures
            WHEN (SELECT status FROM treatment_sessions WHERE id = NEW.session_id) NOT IN ('planned', 'in_progress')
            BEGIN SELECT RAISE(ABORT, 'Procedures are added only to a planned or in-progress session'); END;

            CREATE TRIGGER session_procedures_decimals_insert BEFORE INSERT ON session_procedures
            WHEN {$decimals}
            BEGIN SELECT RAISE(ABORT, 'The fee has more decimals than its currency allows'); END;

            CREATE TRIGGER session_procedures_currency_insert BEFORE INSERT ON session_procedures
            WHEN {$otherCurrency}
            BEGIN SELECT RAISE(ABORT, 'Procedures of one session use one currency'); END;

            CREATE TRIGGER session_procedures_item_insert BEFORE INSERT ON session_procedures
            WHEN {$badItem}
            BEGIN SELECT RAISE(ABORT, 'The plan item must be an accepted item of the session plan and patient with the same service and currency'); END;

            CREATE TRIGGER session_procedures_fixed BEFORE UPDATE ON session_procedures
            WHEN {$fixed}
            BEGIN SELECT RAISE(ABORT, 'Session procedure identity is fixed'); END;

            CREATE TRIGGER session_procedures_session_live BEFORE UPDATE ON session_procedures
            WHEN {$session('OLD', 'status')} IN ('signed', 'cancelled')
            BEGIN SELECT RAISE(ABORT, 'The procedures of a signed or cancelled session are retained unchanged'); END;

            CREATE TRIGGER session_procedures_content_locked BEFORE UPDATE ON session_procedures
            WHEN ({$content}) AND OLD.status <> 'planned'
            BEGIN SELECT RAISE(ABORT, 'A session procedure service, fee, currency and plan item change only while planned'); END;

            CREATE TRIGGER session_procedures_time_locked BEFORE UPDATE ON session_procedures
            WHEN OLD.performed_at IS NOT NEW.performed_at AND NOT (OLD.status = 'planned' AND NEW.status = 'performed')
            BEGIN SELECT RAISE(ABORT, 'The performed time is set once, when the procedure is performed'); END;

            CREATE TRIGGER session_procedures_notes_locked BEFORE UPDATE ON session_procedures
            WHEN OLD.notes IS NOT NEW.notes AND OLD.status NOT IN ('planned', 'performed')
            BEGIN SELECT RAISE(ABORT, 'Notes change only until the procedure is signed'); END;

            CREATE TRIGGER session_procedures_signature_locked BEFORE UPDATE ON session_procedures
            WHEN ({$changed(['signed_at', 'signed_by'])}) AND NOT (OLD.status = 'performed' AND NEW.status = 'signed')
            BEGIN SELECT RAISE(ABORT, 'The signature is set once, when the procedure is signed'); END;

            CREATE TRIGGER session_procedures_decimals_update BEFORE UPDATE ON session_procedures
            WHEN ({$changed(['actual_fee', 'currency_code'])}) AND {$decimals}
            BEGIN SELECT RAISE(ABORT, 'The fee has more decimals than its currency allows'); END;

            CREATE TRIGGER session_procedures_currency_update BEFORE UPDATE ON session_procedures
            WHEN OLD.currency_code IS NOT NEW.currency_code AND {$otherCurrency}
            BEGIN SELECT RAISE(ABORT, 'Procedures of one session use one currency'); END;

            CREATE TRIGGER session_procedures_item_update BEFORE UPDATE ON session_procedures
            WHEN ({$changed(['plan_item_id', 'clinic_service_id', 'currency_code'])}) AND {$badItem}
            BEGIN SELECT RAISE(ABORT, 'The plan item must be an accepted item of the session plan and patient with the same service and currency'); END;

            CREATE TRIGGER session_procedures_transition BEFORE UPDATE ON session_procedures
            WHEN OLD.status <> NEW.status AND NOT {$move('OLD.status', 'NEW.status')}
            BEGIN SELECT RAISE(ABORT, 'This session procedure status change is not allowed'); END;

            CREATE TRIGGER session_procedures_perform_needs_session BEFORE UPDATE ON session_procedures
            WHEN NEW.status = 'performed' AND OLD.status = 'planned' AND {$session('OLD', 'status')} <> 'in_progress'
            BEGIN SELECT RAISE(ABORT, 'A procedure is performed only in an in-progress session'); END;

            CREATE TRIGGER session_procedures_sign_needs_session BEFORE UPDATE ON session_procedures
            WHEN NEW.status = 'signed' AND OLD.status = 'performed' AND {$session('OLD', 'status')} NOT IN ('in_progress', 'completed')
            BEGIN SELECT RAISE(ABORT, 'A procedure is signed only in an in-progress or completed session'); END;

            CREATE TRIGGER session_procedures_final BEFORE UPDATE ON session_procedures
            WHEN OLD.status = 'entered_in_error'
            BEGIN SELECT RAISE(ABORT, 'A voided session procedure is retained unchanged'); END;

            CREATE TRIGGER session_procedures_signed_frozen BEFORE UPDATE ON session_procedures
            WHEN OLD.status = 'signed' AND ({$changed(['notes', 'performed_at', 'plan_item_id', 'clinic_service_id', 'actual_fee', 'currency_code'])})
            BEGIN SELECT RAISE(ABORT, 'A signed session procedure is retained unchanged'); END;

            CREATE TRIGGER session_procedures_no_delete BEFORE DELETE ON session_procedures
            BEGIN SELECT RAISE(ABORT, 'Session procedures are retained'); END;

            CREATE TRIGGER treatment_sessions_procedures_complete BEFORE UPDATE ON treatment_sessions
            WHEN NEW.status = 'completed' AND OLD.status <> 'completed'
                AND EXISTS (SELECT 1 FROM session_procedures WHERE session_id = OLD.id AND status = 'planned')
            BEGIN SELECT RAISE(ABORT, 'A session with a planned procedure cannot be completed'); END;

            CREATE TRIGGER treatment_sessions_procedures_sign BEFORE UPDATE ON treatment_sessions
            WHEN NEW.status = 'signed' AND OLD.status <> 'signed'
                AND EXISTS (SELECT 1 FROM session_procedures WHERE session_id = OLD.id AND status IN ('planned', 'performed'))
            BEGIN SELECT RAISE(ABORT, 'A session with an unsigned procedure cannot be signed'); END;

            CREATE TRIGGER treatment_sessions_procedures_cancel BEFORE UPDATE ON treatment_sessions
            WHEN NEW.status = 'cancelled' AND OLD.status <> 'cancelled'
                AND EXISTS (SELECT 1 FROM session_procedures WHERE session_id = OLD.id AND status <> 'entered_in_error')
            BEGIN SELECT RAISE(ABORT, 'A session with a live procedure cannot be cancelled'); END;

            CREATE TABLE session_procedure_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL,
                procedure_id INTEGER NOT NULL,
                from_status VARCHAR(40) NULL,
                to_status VARCHAR(40) NOT NULL,
                actor_id INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                occurred_at TEXT NOT NULL CHECK ({$stamp('occurred_at')}),
                reason TEXT NULL CHECK (reason IS NULL OR ({$text('reason', 500)})),
                FOREIGN KEY (clinic_id, procedure_id) REFERENCES session_procedures(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                CHECK (
                    (from_status IS NULL AND to_status = 'planned')
                    OR (from_status IS NOT NULL AND {$move('from_status', 'to_status')})
                ),
                CHECK ((to_status = 'entered_in_error' AND reason IS NOT NULL) OR (to_status <> 'entered_in_error' AND reason IS NULL))
            );
            CREATE INDEX session_procedure_events_procedure ON session_procedure_events (clinic_id, procedure_id, id);
            CREATE INDEX session_procedure_events_actor ON session_procedure_events (actor_id);

            CREATE TRIGGER session_procedure_events_chain BEFORE INSERT ON session_procedure_events
            WHEN COALESCE((SELECT to_status FROM session_procedure_events WHERE procedure_id = NEW.procedure_id ORDER BY id DESC LIMIT 1), '') IS NOT COALESCE(NEW.from_status, '')
            BEGIN SELECT RAISE(ABORT, 'Session procedure events follow one another'); END;
            CREATE TRIGGER session_procedure_events_no_update BEFORE UPDATE ON session_procedure_events
            BEGIN SELECT RAISE(ABORT, 'Session procedure events are never changed'); END;
            CREATE TRIGGER session_procedure_events_no_delete BEFORE DELETE ON session_procedure_events
            BEGIN SELECT RAISE(ABORT, 'Session procedure events are retained'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('session_procedures')->exists() || DB::table('session_procedure_events')->exists()) {
            throw new RuntimeException('Cannot drop retained session procedures.');
        }

        DB::unprepared('DROP TRIGGER IF EXISTS treatment_sessions_procedures_complete; DROP TRIGGER IF EXISTS treatment_sessions_procedures_sign; DROP TRIGGER IF EXISTS treatment_sessions_procedures_cancel;');
        Schema::drop('session_procedure_events');
        Schema::drop('session_procedures');
    }
};
