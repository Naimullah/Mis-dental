<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cross-border access approvals: a record of a decision, never a grant of access by itself.
 * A request is fixed once submitted, someone else decides it, and nothing is ever deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        $timestamp = $sqlite ? 'DATETIME' : 'TIMESTAMPTZ';
        $formats = $sqlite ? <<<'SQL'
            CHECK (strftime('%Y-%m-%d %H:%M:%S', valid_from, '+0 seconds') IS valid_from),
            CHECK (strftime('%Y-%m-%d %H:%M:%S', valid_to, '+0 seconds') IS valid_to),
            SQL : '';
        $country = 'CHAR(2) NOT NULL REFERENCES countries (iso2) ON UPDATE RESTRICT ON DELETE RESTRICT';
        $user = 'REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT';

        DB::statement(<<<SQL
            CREATE TABLE cross_border_access_approvals (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                source_country_code {$country},
                destination_country_code {$country},
                purpose VARCHAR(500) NOT NULL CHECK (length(trim(purpose)) > 0 AND length(purpose) <= 500),
                legal_basis_ref VARCHAR(160) NOT NULL CHECK (length(trim(legal_basis_ref)) > 0 AND length(legal_basis_ref) <= 160),
                approval_status VARCHAR(20) NOT NULL CHECK (approval_status IN ('pending', 'approved', 'denied', 'revoked')),
                requested_by BIGINT NOT NULL {$user},
                approved_by BIGINT NULL {$user},
                valid_from {$timestamp} NOT NULL,
                valid_to {$timestamp} NOT NULL,
                created_at {$timestamp} NOT NULL DEFAULT CURRENT_TIMESTAMP,
                {$formats}
                CHECK (source_country_code <> destination_country_code),
                CHECK (valid_from < valid_to),
                CHECK ((approval_status IN ('approved', 'revoked')) = (approved_by IS NOT NULL)),
                CHECK (approved_by IS NULL OR approved_by <> requested_by)
            )
            SQL);
        DB::statement('CREATE INDEX cross_border_approvals_route_idx ON cross_border_access_approvals (clinic_id, source_country_code, destination_country_code, valid_from)');
        DB::statement('CREATE INDEX cross_border_approvals_status_idx ON cross_border_access_approvals (clinic_id, approval_status)');
        DB::statement('CREATE INDEX cross_border_approvals_requester_idx ON cross_border_access_approvals (requested_by)');
        DB::statement('CREATE INDEX cross_border_approvals_approver_idx ON cross_border_access_approvals (approved_by)');

        $insert = "NEW.approval_status <> 'pending'";
        $changed = implode(' OR ', array_map(
            fn (string $column): string => "OLD.{$column} IS DISTINCT FROM NEW.{$column}",
            ['id', 'clinic_id', 'source_country_code', 'destination_country_code', 'purpose', 'legal_basis_ref',
                'requested_by', 'valid_from', 'valid_to', 'created_at'],
        ));
        $transition = "NOT ((OLD.approval_status = 'pending' AND NEW.approval_status IN ('approved', 'denied'))
            OR (OLD.approval_status = 'approved' AND NEW.approval_status = 'revoked' AND NEW.approved_by = OLD.approved_by))";
        $overlap = "NEW.approval_status = 'approved' AND EXISTS (SELECT 1 FROM cross_border_access_approvals AS o
            WHERE o.id <> NEW.id AND o.clinic_id = NEW.clinic_id AND o.approval_status = 'approved'
            AND o.source_country_code = NEW.source_country_code AND o.destination_country_code = NEW.destination_country_code
            AND NEW.valid_from < o.valid_to AND o.valid_from < NEW.valid_to)";

        if ($sqlite) {
            $changed = str_replace('IS DISTINCT FROM', 'IS NOT', $changed);
            $abort = fn (string $name, string $event, string $when, string $message) => DB::unprepared(
                "CREATE TRIGGER cross_border_approvals_{$name} BEFORE {$event} ON cross_border_access_approvals WHEN {$when}
                BEGIN SELECT RAISE(ABORT, '{$message}'); END",
            );
            $abort('pending', 'INSERT', $insert, 'A request starts as pending.');
            $abort('fixed', 'UPDATE', $changed, 'A submitted request cannot be edited.');
            $abort('transition', 'UPDATE', $transition, 'This status change is not allowed.');
            $abort('overlap', 'UPDATE', $overlap, 'Approved windows overlap.');
            $abort('delete', 'DELETE', '1', 'Cross-border approvals are retained.');

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_cross_border_approval() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Cross-border approvals are retained.'; END IF;
                IF TG_OP = 'INSERT' THEN
                    IF {$insert} THEN RAISE EXCEPTION 'A request starts as pending.'; END IF;
                    RETURN NEW;
                END IF;
                IF {$changed} THEN RAISE EXCEPTION 'A submitted request cannot be edited.'; END IF;
                IF {$transition} THEN RAISE EXCEPTION 'This status change is not allowed.'; END IF;
                -- Serialize approvals of one clinic so two transactions cannot both pass the overlap check.
                PERFORM pg_advisory_xact_lock(hashtextextended('cross-border:' || NEW.clinic_id, 0));
                IF {$overlap} THEN RAISE EXCEPTION 'Approved windows overlap.'; END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER cross_border_approvals_guard BEFORE INSERT OR UPDATE OR DELETE ON cross_border_access_approvals
                FOR EACH ROW EXECUTE FUNCTION guard_cross_border_approval();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('cross_border_access_approvals');

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('DROP FUNCTION guard_cross_border_approval()');
        }
    }
};
