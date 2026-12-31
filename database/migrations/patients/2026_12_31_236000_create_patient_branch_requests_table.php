<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table 190: a request to refer or transfer a patient's access from the home branch to another branch of the same clinic.
 * The database keeps the row inside one clinic, allows only the approved state moves and never deletes it. Also adds the
 * (clinic_id, id) key on table 188 that the composite foreign key needs. Times are UTC text `Y-m-d H:i:s`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Patient branch requests currently require SQLite.');
        }

        DB::transaction(function (): void {
            DB::unprepared(<<<'SQL'
                CREATE UNIQUE INDEX cross_border_approvals_clinic_id ON cross_border_access_approvals(clinic_id, id);

                CREATE TABLE patient_branch_requests (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    patient_id BIGINT NOT NULL,
                    source_branch_id BIGINT NOT NULL,
                    destination_branch_id BIGINT NOT NULL,
                    request_type VARCHAR(20) NOT NULL CHECK (request_type IN ('referral', 'transfer')),
                    purpose VARCHAR(80) NOT NULL CHECK (purpose IN ('consultation', 'treatment', 'second_opinion', 'continued_care')),
                    reason TEXT NULL CHECK (reason IS NULL OR length(reason) <= 2000),
                    status VARCHAR(24) NOT NULL CHECK (status IN ('draft', 'submitted', 'accepted', 'rejected', 'cancelled', 'in_progress', 'completed', 'expired')),
                    requested_by BIGINT NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    requested_at TEXT NOT NULL,
                    reviewed_by BIGINT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    reviewed_at TEXT NULL,
                    accepted_at TEXT NULL,
                    completed_at TEXT NULL,
                    expires_at TEXT NULL,
                    accepted_access_grant_id BIGINT NULL,
                    cross_border_approval_id BIGINT NULL,
                    version INTEGER NOT NULL CHECK (version >= 1),
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL,
                    UNIQUE (clinic_id, id),
                    CHECK (source_branch_id <> destination_branch_id),
                    CHECK ((reviewed_by IS NULL) = (reviewed_at IS NULL)),
                    CHECK (status NOT IN ('accepted', 'in_progress', 'completed')
                        OR (accepted_access_grant_id IS NOT NULL AND accepted_at IS NOT NULL AND reviewed_by IS NOT NULL)),
                    CHECK (status <> 'rejected' OR reviewed_by IS NOT NULL),
                    CHECK ((status = 'completed') = (completed_at IS NOT NULL)),
                    FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    FOREIGN KEY (clinic_id, source_branch_id) REFERENCES clinic_branches(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    FOREIGN KEY (clinic_id, destination_branch_id) REFERENCES clinic_branches(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    FOREIGN KEY (clinic_id, accepted_access_grant_id) REFERENCES patient_branch_access(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    FOREIGN KEY (clinic_id, cross_border_approval_id) REFERENCES cross_border_access_approvals(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
                );

                CREATE UNIQUE INDEX patient_branch_requests_open_unique
                    ON patient_branch_requests (clinic_id, patient_id, destination_branch_id)
                    WHERE status IN ('draft', 'submitted', 'accepted', 'in_progress');
                CREATE INDEX patient_branch_requests_patient_idx ON patient_branch_requests (clinic_id, patient_id);
                CREATE INDEX patient_branch_requests_source_idx ON patient_branch_requests (clinic_id, source_branch_id, status);
                CREATE INDEX patient_branch_requests_destination_idx ON patient_branch_requests (clinic_id, destination_branch_id, status);
                CREATE INDEX patient_branch_requests_grant_idx ON patient_branch_requests (clinic_id, accepted_access_grant_id);
                CREATE INDEX patient_branch_requests_approval_idx ON patient_branch_requests (clinic_id, cross_border_approval_id);
                CREATE INDEX patient_branch_requests_requester_idx ON patient_branch_requests (requested_by);
                CREATE INDEX patient_branch_requests_reviewer_idx ON patient_branch_requests (reviewed_by);

                -- Requests start as drafts. Cross-country requests stay refused until a legal and residency policy exists.
                CREATE TRIGGER patient_branch_requests_insert BEFORE INSERT ON patient_branch_requests
                WHEN NEW.status <> 'draft' OR NEW.cross_border_approval_id IS NOT NULL
                    OR EXISTS (SELECT 1 FROM patient_branch_requests WHERE id = NEW.id)
                    OR EXISTS (SELECT 1 FROM patient_branch_requests WHERE clinic_id = NEW.clinic_id AND patient_id = NEW.patient_id
                        AND destination_branch_id = NEW.destination_branch_id AND status IN ('draft', 'submitted', 'accepted', 'in_progress'))
                BEGIN
                    SELECT RAISE(ABORT, 'Invalid or duplicate patient branch request');
                END;

                CREATE TRIGGER patient_branch_requests_update BEFORE UPDATE ON patient_branch_requests
                WHEN NEW.id IS NOT OLD.id OR NEW.clinic_id IS NOT OLD.clinic_id OR NEW.requested_by IS NOT OLD.requested_by
                    OR NEW.created_at IS NOT OLD.created_at OR NEW.version <> OLD.version + 1 OR NEW.cross_border_approval_id IS NOT NULL
                    OR NOT ((OLD.status = 'draft' AND NEW.status IN ('draft', 'submitted', 'cancelled'))
                        OR (OLD.status = 'submitted' AND NEW.status IN ('accepted', 'rejected', 'cancelled', 'expired'))
                        OR (OLD.status = 'accepted' AND NEW.status IN ('in_progress', 'cancelled', 'expired'))
                        OR (OLD.status = 'in_progress' AND NEW.status IN ('completed', 'cancelled', 'expired')))
                    OR (NOT (OLD.status = 'draft' AND NEW.status = 'draft') AND (NEW.patient_id IS NOT OLD.patient_id
                        OR NEW.source_branch_id IS NOT OLD.source_branch_id OR NEW.destination_branch_id IS NOT OLD.destination_branch_id
                        OR NEW.request_type IS NOT OLD.request_type OR NEW.purpose IS NOT OLD.purpose OR NEW.reason IS NOT OLD.reason))
                    OR (OLD.accepted_access_grant_id IS NOT NULL AND NEW.accepted_access_grant_id IS NOT OLD.accepted_access_grant_id)
                    OR (NEW.accepted_access_grant_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM patient_branch_access
                        WHERE id = NEW.accepted_access_grant_id AND clinic_id = NEW.clinic_id AND patient_id = NEW.patient_id
                            AND branch_id = NEW.destination_branch_id))
                BEGIN
                    SELECT RAISE(ABORT, 'Invalid patient branch request change');
                END;

                CREATE TRIGGER patient_branch_requests_no_delete BEFORE DELETE ON patient_branch_requests
                BEGIN
                    SELECT RAISE(ABORT, 'Patient branch request history is retained');
                END;
                SQL);
        });
    }

    public function down(): void
    {
        if (DB::table('patient_branch_requests')->exists()) {
            throw new RuntimeException('Cannot drop patient branch requests containing history.');
        }

        Schema::drop('patient_branch_requests');
        DB::statement('DROP INDEX cross_border_approvals_clinic_id');
    }
};
