<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @param  literal-string  $column
     * @return literal-string
     */
    private function stamp(string $column): string
    {
        return "typeof({$column}) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', {$column}, '+0 seconds') IS {$column}";
    }

    /**
     * @param  literal-string  $alias
     * @return literal-string
     */
    private function overlap(string $alias): string
    {
        return <<<SQL
            {$alias}.clinic_id = NEW.clinic_id
            AND ({$alias}.dentist_id = NEW.dentist_id OR {$alias}.room_id = NEW.room_id)
            AND {$alias}.starts_at < NEW.ends_at AND NEW.starts_at < {$alias}.ends_at
            SQL;
    }

    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Appointment holds currently require the SQLite appointments schema.');
        }

        // UTC seconds match appointments. CURRENT_TIMESTAMP is evaluated at write time, never in an index.
        $blocking = "'pending', 'confirmed', 'arrived', 'in_treatment', 'completed'";
        $liveHold = <<<SQL
            EXISTS (
                SELECT 1 FROM appointment_holds h
                WHERE h.status = 'held' AND h.expires_at > CURRENT_TIMESTAMP AND {$this->overlap('h')}
            )
            SQL;

        DB::unprepared(<<<SQL
            CREATE TABLE appointment_holds (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id INTEGER NOT NULL,
                dentist_id INTEGER NOT NULL,
                patient_id INTEGER NOT NULL,
                room_id INTEGER NULL,
                starts_at TEXT NOT NULL CHECK ({$this->stamp('starts_at')}),
                ends_at TEXT NOT NULL CHECK ({$this->stamp('ends_at')}),
                expires_at TEXT NOT NULL CHECK ({$this->stamp('expires_at')}),
                hold_token_hash CHAR(64) NOT NULL UNIQUE CHECK (
                    typeof(hold_token_hash) = 'text' AND length(hold_token_hash) = 64
                    AND instr(hold_token_hash, char(0)) = 0 AND hold_token_hash NOT GLOB '*[^0-9a-f]*'
                ),
                status VARCHAR(40) NOT NULL CHECK (status IN ('held', 'converted', 'released', 'expired')),
                deleted_at TEXT NULL CHECK (deleted_at IS NULL OR ({$this->stamp('deleted_at')})),
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, dentist_id) REFERENCES dentists(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, branch_id, room_id) REFERENCES clinic_rooms(clinic_id, branch_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                CHECK (expires_at <= starts_at AND starts_at < ends_at),
                CHECK (deleted_at IS NULL OR status IN ('released', 'expired'))
            );
            CREATE INDEX appointment_holds_parties ON appointment_holds (clinic_id, branch_id, dentist_id, patient_id, room_id);
            CREATE INDEX appointment_holds_dentist ON appointment_holds (clinic_id, dentist_id, starts_at) WHERE status = 'held';
            CREATE INDEX appointment_holds_room ON appointment_holds (clinic_id, room_id, starts_at) WHERE status = 'held';
            CREATE INDEX appointment_holds_expiry ON appointment_holds (clinic_id, branch_id, status, expires_at);

            CREATE TRIGGER appointment_holds_initial BEFORE INSERT ON appointment_holds
            WHEN NEW.status <> 'held' OR NEW.expires_at <= CURRENT_TIMESTAMP OR NEW.deleted_at IS NOT NULL
            BEGIN SELECT RAISE(ABORT, 'A hold must start live'); END;

            CREATE TRIGGER appointment_holds_no_replace BEFORE INSERT ON appointment_holds
            WHEN EXISTS (SELECT 1 FROM appointment_holds WHERE id = NEW.id OR hold_token_hash = NEW.hold_token_hash)
            BEGIN SELECT RAISE(ABORT, 'Appointment holds cannot be replaced'); END;

            CREATE TRIGGER appointment_holds_fixed BEFORE UPDATE ON appointment_holds
            WHEN NEW.id IS NOT OLD.id OR NEW.clinic_id IS NOT OLD.clinic_id OR NEW.branch_id IS NOT OLD.branch_id
                OR NEW.dentist_id IS NOT OLD.dentist_id OR NEW.patient_id IS NOT OLD.patient_id OR NEW.room_id IS NOT OLD.room_id
                OR NEW.starts_at IS NOT OLD.starts_at OR NEW.ends_at IS NOT OLD.ends_at OR NEW.expires_at IS NOT OLD.expires_at
                OR NEW.hold_token_hash IS NOT OLD.hold_token_hash
            BEGIN SELECT RAISE(ABORT, 'Hold details cannot be changed'); END;

            CREATE TRIGGER appointment_holds_transition BEFORE UPDATE ON appointment_holds
            WHEN NEW.status <> OLD.status AND (
                OLD.status <> 'held' OR NEW.deleted_at IS NOT NULL
                OR (NEW.status = 'expired') <> (OLD.expires_at <= CURRENT_TIMESTAMP)
            )
            BEGIN SELECT RAISE(ABORT, 'Invalid appointment hold transition'); END;

            CREATE TRIGGER appointment_holds_no_delete BEFORE DELETE ON appointment_holds
            BEGIN SELECT RAISE(ABORT, 'Appointment holds are retained'); END;

            CREATE TRIGGER appointment_holds_reserve BEFORE INSERT ON appointment_holds
            WHEN {$liveHold} OR EXISTS (
                SELECT 1 FROM appointments a
                WHERE a.status IN ({$blocking}) AND {$this->overlap('a')}
                    AND (a.status <> 'pending' OR a.pending_expires_at > CURRENT_TIMESTAMP)
            )
            BEGIN SELECT RAISE(ABORT, 'Appointment slot is unavailable'); END;

            CREATE TRIGGER appointments_check_holds_insert BEFORE INSERT ON appointments
            WHEN NEW.status IN ({$blocking}) AND {$liveHold}
            BEGIN SELECT RAISE(ABORT, 'Appointment slot is held'); END;

            CREATE TRIGGER appointments_check_holds_update
            BEFORE UPDATE OF dentist_id, room_id, starts_at, ends_at, status, pending_expires_at ON appointments
            WHEN NEW.status IN ({$blocking}) AND {$liveHold}
            BEGIN SELECT RAISE(ABORT, 'Appointment slot is held'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('appointment_holds')->exists()) {
            throw new RuntimeException('Cannot drop retained appointment holds.');
        }

        DB::unprepared('DROP TRIGGER IF EXISTS appointments_check_holds_insert;
            DROP TRIGGER IF EXISTS appointments_check_holds_update;');
        Schema::drop('appointment_holds');
    }
};
