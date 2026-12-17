<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How finance documents are numbered: one policy per clinic, document type and scope, where an empty branch means the
 * whole clinic and a branch value overrides it for that branch. The prefix is short and safe (capital letters, digits,
 * hyphens), the year is optional, the width is 3 to 12, and the counter resets never or yearly (a yearly reset needs
 * the year in the number, otherwise numbers would repeat). Clinic, branch scope and document type are fixed after
 * creation; policies are created inactive, archived only when inactive, and never deleted. At most one non-archived
 * policy exists per scope, active or not, so switching one on or off never clashes and a restore that would clash is
 * refused. Counters live in the later `document_number_sequences` table; editing a policy never renumbers anything
 * already issued. This migration refuses PostgreSQL, like the appointments tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Document numbering policies currently require SQLite.');
        }

        $types = "'invoice', 'receipt', 'credit_note', 'refund', 'payment', 'quotation'";

        DB::unprepared(<<<SQL
            CREATE TABLE document_numbering_policies (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id INTEGER NULL,
                document_type VARCHAR(40) NOT NULL CHECK (typeof(document_type) = 'text' AND document_type IN ({$types})),
                prefix VARCHAR(20) NOT NULL CHECK (
                    typeof(prefix) = 'text' AND length(prefix) BETWEEN 1 AND 20
                    AND prefix GLOB '[A-Z0-9]*' AND prefix NOT GLOB '*[^A-Z0-9-]*'
                ),
                include_year BOOLEAN NOT NULL CHECK (typeof(include_year) = 'integer' AND include_year IN (0, 1)),
                number_width SMALLINT NOT NULL CHECK (typeof(number_width) = 'integer' AND number_width BETWEEN 3 AND 12),
                reset_period VARCHAR(20) NOT NULL CHECK (typeof(reset_period) = 'text' AND reset_period IN ('never', 'yearly')),
                is_active BOOLEAN NOT NULL CHECK (typeof(is_active) = 'integer' AND is_active IN (0, 1)),
                created_at DATETIME NULL,
                updated_at DATETIME NULL,
                deleted_at DATETIME NULL,
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id)
                    ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (clinic_id, id),
                CHECK (reset_period <> 'yearly' OR include_year = 1),
                CHECK (deleted_at IS NULL OR is_active = 0)
            );
            CREATE INDEX document_numbering_policies_branch ON document_numbering_policies (clinic_id, branch_id);
            CREATE INDEX document_numbering_policies_type ON document_numbering_policies (clinic_id, document_type);
            CREATE UNIQUE INDEX document_numbering_policies_scope
                ON document_numbering_policies (clinic_id, document_type, COALESCE(branch_id, 0)) WHERE deleted_at IS NULL;

            CREATE TRIGGER document_numbering_policies_guard_update BEFORE UPDATE ON document_numbering_policies
            WHEN OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.branch_id IS NOT NEW.branch_id
                OR OLD.document_type IS NOT NEW.document_type OR OLD.created_at IS NOT NEW.created_at
                OR (OLD.deleted_at IS NOT NULL AND (
                    OLD.prefix IS NOT NEW.prefix OR OLD.include_year IS NOT NEW.include_year OR OLD.number_width IS NOT NEW.number_width
                    OR OLD.reset_period IS NOT NEW.reset_period OR NEW.is_active <> 0
                ))
            BEGIN
                SELECT RAISE(ABORT, 'Document numbering policy identity or restoration conflict');
            END;

            CREATE TRIGGER document_numbering_policies_no_delete BEFORE DELETE ON document_numbering_policies
            BEGIN
                SELECT RAISE(ABORT, 'Document numbering policies are retained');
            END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('document_numbering_policies')->exists()) {
            throw new RuntimeException('Cannot drop retained document numbering policies.');
        }

        Schema::drop('document_numbering_policies');
    }
};
