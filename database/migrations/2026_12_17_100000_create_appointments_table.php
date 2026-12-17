<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Appointments of a branch, and the per-clinic counter behind `appointment_no`. Times are UTC text `Y-m-d H:i:s`
 * (SQLite has no TIMESTAMPTZ). Clinic, branch, patient, number, source, creator and creation time are fixed after
 * creation; a booking starts pending or confirmed (staff, online) or arrived (walk-in) and then moves only along
 * the allowed path; final states never change except for archiving. Pending, confirmed, arrived, in-treatment and
 * completed appointments hold their dentist's and room's time: overlaps are refused. A pending hold needs an expiry,
 * which the `expire` action honours; a trigger cannot read the clock. Booking rules that read other tables
 * (schedules, patient access, assignments, buffers) live in the service, because triggers that read other tables break
 * their rebuilds. PostgreSQL exclusion constraints and the race test are not built; this migration refuses PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Appointments currently require SQLite.');
        }

        $stamp = static fn (string $c): string => "typeof({$c}) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', {$c}, '+0 seconds') IS {$c}";
        $states = "'pending', 'confirmed', 'arrived', 'in_treatment', 'completed', 'cancelled', 'no_show', 'expired'";
        $blocking = "'pending', 'confirmed', 'arrived', 'in_treatment', 'completed'";
        $final = "'completed', 'cancelled', 'no_show', 'expired'";
        $changed = static fn (array $columns): string => implode(' OR ', array_map(static fn (string $c): string => "OLD.{$c} IS NOT NEW.{$c}", $columns));
        $overlap = static fn (string $column): string => <<<SQL
            NEW.status IN ({$blocking}) AND NEW.{$column} IS NOT NULL AND EXISTS (
                SELECT 1 FROM appointments o
                WHERE o.id IS NOT NEW.id AND o.{$column} = NEW.{$column} AND o.status IN ({$blocking})
                    AND o.starts_at < NEW.ends_at AND NEW.starts_at < o.ends_at
            )
            SQL;
        $identity = $changed(['id', 'clinic_id', 'branch_id', 'patient_id', 'appointment_no', 'source', 'created_by', 'created_at']);
        $business = $changed(['dentist_id', 'room_id', 'clinic_service_id', 'starts_at', 'ends_at', 'reason', 'pending_expires_at']);
        $pairs = "(OLD.status = 'pending' AND NEW.status IN ('confirmed', 'cancelled', 'expired'))
            OR (OLD.status = 'confirmed' AND NEW.status IN ('arrived', 'cancelled', 'no_show'))
            OR (OLD.status = 'arrived' AND NEW.status IN ('in_treatment', 'cancelled'))
            OR (OLD.status = 'in_treatment' AND NEW.status = 'completed')";

        DB::unprepared(<<<SQL
            CREATE TABLE appointment_number_sequences (
                clinic_id INTEGER NOT NULL PRIMARY KEY REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                last_value INTEGER NOT NULL CHECK (typeof(last_value) = 'integer' AND last_value > 0)
            );
            CREATE TRIGGER appointment_sequences_no_replace BEFORE INSERT ON appointment_number_sequences
            WHEN EXISTS (SELECT 1 FROM appointment_number_sequences WHERE clinic_id = NEW.clinic_id)
            BEGIN SELECT RAISE(ABORT, 'Appointment number counters cannot be replaced'); END;
            CREATE TRIGGER appointment_sequences_increment_only BEFORE UPDATE ON appointment_number_sequences
            WHEN NEW.clinic_id <> OLD.clinic_id OR NEW.last_value <> OLD.last_value + 1
            BEGIN SELECT RAISE(ABORT, 'Appointment number counters must advance by one'); END;
            CREATE TRIGGER appointment_sequences_no_delete BEFORE DELETE ON appointment_number_sequences
            BEGIN SELECT RAISE(ABORT, 'Appointment number counters are retained'); END;

            CREATE TABLE appointments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id INTEGER NOT NULL,
                patient_id INTEGER NOT NULL,
                dentist_id INTEGER NOT NULL,
                room_id INTEGER NULL,
                clinic_service_id INTEGER NOT NULL,
                appointment_no VARCHAR(40) NOT NULL CHECK (
                    typeof(appointment_no) = 'text' AND length(appointment_no) BETWEEN 9 AND 40
                    AND appointment_no GLOB 'AP-[0-9]*' AND substr(appointment_no, 4) NOT GLOB '*[^0-9]*'
                ),
                starts_at TEXT NOT NULL CHECK ({$stamp('starts_at')}),
                ends_at TEXT NOT NULL CHECK ({$stamp('ends_at')}),
                status VARCHAR(40) NOT NULL CHECK (typeof(status) = 'text' AND status IN ({$states})),
                source VARCHAR(40) NOT NULL CHECK (typeof(source) = 'text' AND source IN ('staff', 'walk_in', 'online')),
                pending_expires_at TEXT NULL CHECK (pending_expires_at IS NULL OR ({$stamp('pending_expires_at')})),
                reason TEXT NULL CHECK (
                    reason IS NULL OR (typeof(reason) = 'text' AND length(reason) <= 2000 AND instr(reason, char(0)) = 0)
                ),
                created_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                deleted_at DATETIME NULL,
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, dentist_id) REFERENCES dentists(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, branch_id, room_id) REFERENCES clinic_rooms(clinic_id, branch_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, clinic_service_id) REFERENCES clinic_services(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (clinic_id, appointment_no),
                UNIQUE (clinic_id, id),
                UNIQUE (clinic_id, branch_id, id),
                CHECK (starts_at < ends_at AND (julianday(ends_at) - julianday(starts_at)) <= 1),
                CHECK (
                    (status = 'pending' AND pending_expires_at IS NOT NULL AND pending_expires_at <= starts_at)
                    OR (status <> 'pending' AND pending_expires_at IS NULL)
                ),
                CHECK (deleted_at IS NULL OR status IN ('cancelled', 'no_show', 'expired'))
            );
            CREATE INDEX appointments_branch_start ON appointments (clinic_id, branch_id, starts_at);
            CREATE INDEX appointments_dentist_start ON appointments (dentist_id, starts_at);
            CREATE INDEX appointments_room_start ON appointments (room_id, starts_at);
            CREATE INDEX appointments_patient ON appointments (clinic_id, patient_id);
            CREATE INDEX appointments_service ON appointments (clinic_id, clinic_service_id);
            CREATE INDEX appointments_expiry ON appointments (status, pending_expires_at);

            CREATE TRIGGER appointments_guard_insert BEFORE INSERT ON appointments
            WHEN NEW.deleted_at IS NOT NULL OR NOT (
                (NEW.status IN ('pending', 'confirmed') AND NEW.source IN ('staff', 'online'))
                OR (NEW.status = 'arrived' AND NEW.source = 'walk_in')
            )
            BEGIN SELECT RAISE(ABORT, 'An appointment starts pending or confirmed, or arrived for a walk-in'); END;

            CREATE TRIGGER appointments_dentist_overlap_insert BEFORE INSERT ON appointments
            WHEN {$overlap('dentist_id')}
            BEGIN SELECT RAISE(ABORT, 'Appointment overlaps another appointment of the dentist'); END;
            CREATE TRIGGER appointments_room_overlap_insert BEFORE INSERT ON appointments
            WHEN {$overlap('room_id')}
            BEGIN SELECT RAISE(ABORT, 'Appointment overlaps another appointment in the room'); END;

            CREATE TRIGGER appointments_identity BEFORE UPDATE ON appointments
            WHEN {$identity}
            BEGIN SELECT RAISE(ABORT, 'Appointment identity is fixed'); END;

            CREATE TRIGGER appointments_transition BEFORE UPDATE ON appointments
            WHEN OLD.status <> NEW.status AND NOT ({$pairs})
            BEGIN SELECT RAISE(ABORT, 'This appointment status change is not allowed'); END;

            CREATE TRIGGER appointments_frozen BEFORE UPDATE ON appointments
            WHEN ({$business}) AND (
                OLD.status IN ({$final})
                OR (OLD.status IN ('arrived', 'in_treatment') AND ({$changed(['dentist_id', 'clinic_service_id', 'starts_at', 'ends_at', 'pending_expires_at'])}))
            )
            BEGIN SELECT RAISE(ABORT, 'This appointment can no longer be changed'); END;

            CREATE TRIGGER appointments_dentist_overlap_update BEFORE UPDATE ON appointments
            WHEN {$overlap('dentist_id')}
            BEGIN SELECT RAISE(ABORT, 'Appointment overlaps another appointment of the dentist'); END;
            CREATE TRIGGER appointments_room_overlap_update BEFORE UPDATE ON appointments
            WHEN {$overlap('room_id')}
            BEGIN SELECT RAISE(ABORT, 'Appointment overlaps another appointment in the room'); END;

            CREATE TRIGGER appointments_no_delete BEFORE DELETE ON appointments
            BEGIN SELECT RAISE(ABORT, 'Appointments are retained'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('appointments')->exists()) {
            throw new RuntimeException('Cannot drop retained appointments.');
        }

        Schema::drop('appointments');
        Schema::drop('appointment_number_sequences');
    }
};
