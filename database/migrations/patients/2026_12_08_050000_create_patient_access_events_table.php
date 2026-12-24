<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(file_get_contents(database_path('sql/s01/patient_access_events.sql')));

            return;
        }

        $this->requireSqliteWithForeignKeys();

        DB::transaction(function (): void {
            DB::statement(<<<'SQL'
                CREATE TABLE patient_access_events (
                    id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL CHECK (id > 0),
                    clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    branch_id INTEGER NOT NULL,
                    patient_id INTEGER NOT NULL,
                    user_id INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    action VARCHAR(40) NOT NULL,
                    result VARCHAR(40) NOT NULL CHECK (result IN ('allowed', 'denied')),
                    purpose VARCHAR(40) NOT NULL,
                    occurred_at TEXT NOT NULL
                        CHECK (strftime('%Y-%m-%d %H:%M:%S', occurred_at, '+0 seconds') IS occurred_at),
                    FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    CHECK (
                        (action = 'patient_viewed' AND purpose = 'patient_record_view')
                        OR (action = 'patient_editor_opened' AND purpose = 'patient_record_edit')
                        OR (action = 'patient_demographics_updated' AND purpose = 'patient_demographics_update')
                    )
                )
                SQL);

            DB::unprepared(<<<'SQL'
                CREATE INDEX patient_access_events_patient_timeline_idx
                    ON patient_access_events (clinic_id, patient_id, occurred_at);
                CREATE INDEX patient_access_events_branch_timeline_idx
                    ON patient_access_events (clinic_id, branch_id, occurred_at);
                CREATE INDEX patient_access_events_actor_timeline_idx
                    ON patient_access_events (clinic_id, user_id, occurred_at);

                -- REPLACE can skip DELETE triggers when recursive triggers are disabled.
                -- An automatically generated id presents as -1 before insertion, which cannot be stored.
                CREATE TRIGGER patient_access_events_no_replace BEFORE INSERT ON patient_access_events
                WHEN EXISTS (SELECT 1 FROM patient_access_events WHERE id = NEW.id)
                BEGIN
                    SELECT RAISE(ABORT, 'Patient access events cannot be replaced');
                END;

                CREATE TRIGGER patient_access_events_no_update BEFORE UPDATE ON patient_access_events
                BEGIN
                    SELECT RAISE(ABORT, 'Patient access events are append-only');
                END;

                CREATE TRIGGER patient_access_events_no_delete BEFORE DELETE ON patient_access_events
                BEGIN
                    SELECT RAISE(ABORT, 'Patient access events are append-only');
                END;
                SQL);
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            if (DB::table('patient_access_events')->exists()) {
                throw new RuntimeException('Cannot drop retained patient_access_events.');
            }
            Schema::drop('patient_access_events');
            DB::statement('DROP FUNCTION guard_patient_access_events()');

            return;
        }

        $this->requireSqliteWithForeignKeys();

        DB::transaction(function (): void {
            if (DB::table('patient_access_events')->exists()) {
                throw new RuntimeException('Cannot drop patient access events containing evidentiary records.');
            }

            Schema::drop('patient_access_events');
        });
    }

    private function requireSqliteWithForeignKeys(): void
    {
        if (! DB::connection() instanceof SQLiteConnection
            || (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys !== 1) {
            throw new RuntimeException('Patient access events require SQLite with foreign keys enabled.');
        }
    }
};
