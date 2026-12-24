<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(file_get_contents(database_path('sql/s01/patient_branch_access.sql')));

            return;
        }

        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Patient branch access is approved for SQLite only.');
        }

        // Compare only canonical UTC timestamps. The modifier normalizes invalid calendar dates
        // and IS rejects a NULL parse result instead of allowing it through a CHECK.
        DB::statement(<<<'SQL'
            CREATE TABLE patient_branch_access (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                patient_id INTEGER NOT NULL,
                branch_id INTEGER NOT NULL,
                grant_basis VARCHAR(40) NOT NULL,
                purpose VARCHAR(40) NOT NULL,
                grant_status VARCHAR(40) NOT NULL CHECK (grant_status IN ('active', 'revoked', 'expired')),
                granted_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                granted_at TEXT NOT NULL CHECK (strftime('%Y-%m-%d %H:%M:%S', granted_at, '+0 seconds') IS granted_at),
                expires_at TEXT NULL CHECK (expires_at IS NULL OR strftime('%Y-%m-%d %H:%M:%S', expires_at, '+0 seconds') IS expires_at),
                revoked_by INTEGER NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                revoked_at TEXT NULL CHECK (revoked_at IS NULL OR strftime('%Y-%m-%d %H:%M:%S', revoked_at, '+0 seconds') IS revoked_at),
                FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (clinic_id, id),
                CHECK (
                    (grant_basis = 'registration' AND purpose = 'registration')
                    OR (grant_basis IN ('verified_visit', 'manual_approval') AND purpose IN ('care', 'follow_up'))
                    OR (grant_basis = 'referral' AND purpose = 'referral')
                ),
                CHECK (expires_at IS NOT NULL OR grant_basis = 'registration'),
                CHECK (expires_at IS NULL OR expires_at > granted_at),
                CHECK (grant_basis = 'registration' OR julianday(expires_at) <= julianday(granted_at) + 30),
                CHECK (grant_status <> 'expired' OR expires_at IS NOT NULL),
                CHECK (
                    (grant_status IN ('active', 'expired') AND revoked_by IS NULL AND revoked_at IS NULL)
                    OR (grant_status = 'revoked' AND revoked_by IS NOT NULL AND revoked_at IS NOT NULL AND revoked_at >= granted_at)
                )
            )
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE UNIQUE INDEX patient_branch_access_active_unique
                ON patient_branch_access (clinic_id, patient_id, branch_id) WHERE grant_status = 'active';
            CREATE INDEX patient_branch_access_branch_status_idx
                ON patient_branch_access (clinic_id, branch_id, grant_status, expires_at);
            CREATE INDEX patient_branch_access_patient_status_idx
                ON patient_branch_access (clinic_id, patient_id, grant_status);

            -- Block replacement before SQLite can implicitly delete an existing row.
            CREATE TRIGGER patient_branch_access_guard_insert BEFORE INSERT ON patient_branch_access
            WHEN NEW.grant_status <> 'active'
                OR (NEW.grant_basis <> 'registration' AND NEW.expires_at <= CURRENT_TIMESTAMP)
                OR EXISTS (SELECT 1 FROM patient_branch_access WHERE id = NEW.id)
                OR EXISTS (
                    SELECT 1 FROM patient_branch_access
                    WHERE clinic_id = NEW.clinic_id AND patient_id = NEW.patient_id
                        AND branch_id = NEW.branch_id AND grant_status = 'active'
                )
            BEGIN
                SELECT RAISE(ABORT, 'Invalid or duplicate patient branch grant');
            END;

            CREATE TRIGGER patient_branch_access_guard_update BEFORE UPDATE ON patient_branch_access
            WHEN OLD.grant_status <> 'active'
                OR (NEW.grant_status NOT IN ('revoked', 'expired'))
                OR (NEW.grant_status = 'expired' AND (NEW.expires_at IS NULL OR NEW.expires_at > CURRENT_TIMESTAMP))
                OR NEW.id IS NOT OLD.id
                OR NEW.clinic_id IS NOT OLD.clinic_id
                OR NEW.patient_id IS NOT OLD.patient_id
                OR NEW.branch_id IS NOT OLD.branch_id
                OR NEW.grant_basis IS NOT OLD.grant_basis
                OR NEW.purpose IS NOT OLD.purpose
                OR NEW.granted_by IS NOT OLD.granted_by
                OR NEW.granted_at IS NOT OLD.granted_at
                OR NEW.expires_at IS NOT OLD.expires_at
            BEGIN
                SELECT RAISE(ABORT, 'Invalid patient branch grant transition');
            END;

            CREATE TRIGGER patient_branch_access_no_delete BEFORE DELETE ON patient_branch_access
            BEGIN
                SELECT RAISE(ABORT, 'Patient branch grant history is retained');
            END;
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            if (DB::table('patient_branch_access')->exists()) {
                throw new RuntimeException('Cannot drop retained patient_branch_access.');
            }
            Schema::drop('patient_branch_access');
            DB::statement('DROP FUNCTION guard_patient_branch_access()');

            return;
        }

        if (DB::table('patient_branch_access')->exists()) {
            throw new RuntimeException('Cannot drop patient branch access containing grant history.');
        }

        Schema::dropIfExists('patient_branch_access');
    }
};
