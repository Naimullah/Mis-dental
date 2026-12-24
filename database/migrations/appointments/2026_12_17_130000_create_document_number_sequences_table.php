<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The counters behind document numbers: one row per numbering policy and period (`ALL` when the policy never restarts,
 * a four-digit year when it restarts yearly), holding the last number issued. Only the allocator service writes here.
 * The database itself keeps the counters honest: a counter starts at 1, only ever rises by exactly 1, never changes
 * clinic, policy or period, is never deleted, and can only be created or advanced while its policy is active and not
 * archived and its period matches the policy's restart rule. No audit column and no created time: the issuing
 * document is the evidence. This migration refuses PostgreSQL, like the other numbering tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Document number sequences currently require SQLite.');
        }

        $usable = <<<'SQL'
            NOT EXISTS (
                SELECT 1 FROM document_numbering_policies p
                WHERE p.clinic_id = NEW.clinic_id AND p.id = NEW.numbering_policy_id AND p.is_active = 1 AND p.deleted_at IS NULL
                    AND ((p.reset_period = 'never' AND NEW.period_key = 'ALL') OR (p.reset_period = 'yearly' AND NEW.period_key <> 'ALL'))
            )
            SQL;

        DB::unprepared(<<<SQL
            CREATE TABLE document_number_sequences (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                numbering_policy_id INTEGER NOT NULL,
                period_key VARCHAR(40) NOT NULL CHECK (
                    typeof(period_key) = 'text' AND (period_key = 'ALL' OR (period_key GLOB '2[0-9][0-9][0-9]'))
                ),
                current_value BIGINT NOT NULL CHECK (typeof(current_value) = 'integer' AND current_value >= 1),
                updated_at DATETIME NOT NULL CHECK (typeof(updated_at) = 'text' AND updated_at = strftime('%Y-%m-%d %H:%M:%S', updated_at)),
                FOREIGN KEY (clinic_id, numbering_policy_id) REFERENCES document_numbering_policies(clinic_id, id)
                    ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (numbering_policy_id, period_key)
            );
            CREATE INDEX document_number_sequences_policy ON document_number_sequences (clinic_id, numbering_policy_id);

            CREATE TRIGGER document_number_sequences_start BEFORE INSERT ON document_number_sequences
            WHEN NEW.current_value <> 1 OR {$usable}
            BEGIN
                SELECT RAISE(ABORT, 'A document number counter starts at 1 for an active policy and its own period');
            END;

            CREATE TRIGGER document_number_sequences_advance BEFORE UPDATE ON document_number_sequences
            WHEN OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.numbering_policy_id IS NOT NEW.numbering_policy_id
                OR OLD.period_key IS NOT NEW.period_key OR NEW.current_value <> OLD.current_value + 1 OR {$usable}
            BEGIN
                SELECT RAISE(ABORT, 'A document number counter only rises by one, for an active policy');
            END;

            CREATE TRIGGER document_number_sequences_no_delete BEFORE DELETE ON document_number_sequences
            BEGIN
                SELECT RAISE(ABORT, 'Document number counters are retained');
            END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('document_number_sequences')->exists()) {
            throw new RuntimeException('Cannot drop retained document number counters.');
        }

        Schema::drop('document_number_sequences');
    }
};
