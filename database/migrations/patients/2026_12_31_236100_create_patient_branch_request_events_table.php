<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Request events currently require SQLite.');
        }

        DB::transaction(function (): void {
            DB::unprepared(<<<'SQL'
                CREATE TABLE patient_branch_request_events (
                    id INTEGER PRIMARY KEY AUTOINCREMENT CHECK (id > 0),
                    clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                    request_id BIGINT NOT NULL,
                    actor_user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
                    from_status VARCHAR(24),
                    to_status VARCHAR(24) NOT NULL,
                    event_type VARCHAR(40) NOT NULL,
                    reason_code VARCHAR(80) CHECK (reason_code IS NULL OR length(reason_code) BETWEEN 1 AND 80),
                    occurred_at DATETIME NOT NULL CHECK (datetime(occurred_at,'+0 seconds') IS occurred_at),
                    FOREIGN KEY (clinic_id,request_id) REFERENCES patient_branch_requests(clinic_id,id) ON DELETE RESTRICT,
                    CHECK (
                        (event_type = 'created' AND from_status IS NULL AND to_status = 'draft')
                        OR (from_status IS NOT NULL AND (
                            (event_type = 'submitted' AND from_status = 'draft' AND to_status = 'submitted')
                            OR (event_type = 'accepted' AND from_status = 'submitted' AND to_status = 'accepted')
                            OR (event_type = 'rejected' AND from_status = 'submitted' AND to_status = 'rejected')
                            OR (event_type = 'started' AND from_status = 'accepted' AND to_status = 'in_progress')
                            OR (event_type = 'completed' AND from_status = 'in_progress' AND to_status = 'completed')
                            OR (event_type = 'cancelled' AND from_status IN ('draft','submitted','accepted','in_progress') AND to_status = 'cancelled')
                            OR (event_type = 'expired' AND from_status IN ('submitted','accepted','in_progress') AND to_status = 'expired')
                        ))
                    )
                );
                CREATE INDEX branch_events_clinic ON patient_branch_request_events(clinic_id);
                CREATE INDEX branch_events_request ON patient_branch_request_events(request_id);
                CREATE INDEX branch_events_actor ON patient_branch_request_events(actor_user_id);
                CREATE INDEX branch_events_timeline ON patient_branch_request_events(clinic_id,request_id,occurred_at,id);

                CREATE TRIGGER branch_events_append BEFORE INSERT ON patient_branch_request_events
                WHEN NEW.reason_code IS NOT NULL
                    OR EXISTS (SELECT 1 FROM patient_branch_request_events WHERE id = NEW.id)
                    OR NOT EXISTS (SELECT 1 FROM patient_branch_requests
                        WHERE clinic_id = NEW.clinic_id AND id = NEW.request_id AND status = NEW.to_status
                          AND (NEW.event_type <> 'created' OR (version = 1 AND requested_by = NEW.actor_user_id))
                          AND (NEW.event_type NOT IN ('accepted','rejected') OR reviewed_by = NEW.actor_user_id))
                    OR EXISTS (
                        SELECT 1 FROM patient_branch_request_events
                        WHERE clinic_id = NEW.clinic_id AND request_id = NEW.request_id
                          AND id = (SELECT max(id) FROM patient_branch_request_events
                                    WHERE clinic_id = NEW.clinic_id AND request_id = NEW.request_id)
                          AND (to_status IS NOT NEW.from_status OR occurred_at > NEW.occurred_at
                               OR (NEW.id > 0 AND NEW.id <= id))
                    )
                BEGIN SELECT RAISE(ABORT, 'Invalid branch request event'); END;

                CREATE TRIGGER branch_events_immutable BEFORE UPDATE ON patient_branch_request_events
                BEGIN SELECT RAISE(ABORT, 'Branch request events are immutable'); END;
                CREATE TRIGGER branch_events_retain BEFORE DELETE ON patient_branch_request_events
                BEGIN SELECT RAISE(ABORT, 'Branch request events are retained'); END;
                SQL);
        });
    }

    public function down(): void
    {
        if (DB::table('patient_branch_request_events')->exists()) {
            throw new RuntimeException('Branch request events must be retained.');
        }
        Schema::drop('patient_branch_request_events');
    }
};
