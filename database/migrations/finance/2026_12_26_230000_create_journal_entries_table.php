<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table 137: journal headers. Rows are never deleted. Nothing can be posted until table 143
 * adds the lines; that migration replaces the journal_entries_unposted trigger with the balance rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        $checks = $sqlite ? "CHECK (date(accounting_date,'+0 days') IS accounting_date)," : '';
        DB::statement(<<<SQL
            CREATE TABLE journal_entries (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                legal_entity_id BIGINT NOT NULL,
                branch_id BIGINT NULL,
                journal_no VARCHAR(40) NOT NULL CHECK (length(trim(journal_no)) > 0 AND length(journal_no) <= 40),
                accounting_date DATE NOT NULL,
                currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                description TEXT NULL CHECK (description IS NULL OR length(description) <= 1000),
                source_module VARCHAR(160) NOT NULL CHECK (length(trim(source_module)) > 0 AND length(source_module) <= 160),
                source_event_key VARCHAR(160) NOT NULL CHECK (length(trim(source_event_key)) > 0 AND length(source_event_key) <= 160),
                status VARCHAR(40) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','posted','reversed')),
                created_by BIGINT NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                posted_by BIGINT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                posted_at TIMESTAMPTZ NULL,
                created_at TIMESTAMPTZ NOT NULL,
                reversal_of_id BIGINT NULL,
                {$checks}
                CHECK ((posted_by IS NULL) = (posted_at IS NULL)),
                CHECK (status <> 'draft' OR posted_by IS NULL),
                CHECK (status <> 'posted' OR posted_by IS NOT NULL),
                CHECK (reversal_of_id IS NULL OR reversal_of_id <> id),
                UNIQUE (clinic_id, id),
                UNIQUE (clinic_id, journal_no),
                UNIQUE (clinic_id, source_module, source_event_key),
                FOREIGN KEY (clinic_id, legal_entity_id) REFERENCES clinic_legal_entities (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, reversal_of_id) REFERENCES journal_entries (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX journal_entries_one_reversal ON journal_entries (clinic_id, reversal_of_id) WHERE reversal_of_id IS NOT NULL');
        DB::statement('CREATE INDEX journal_entries_lookup_idx ON journal_entries (clinic_id, legal_entity_id, branch_id, currency_code, created_by)');
        DB::statement('CREATE INDEX journal_entries_date_idx ON journal_entries (clinic_id, accounting_date)');
        DB::statement('CREATE INDEX journal_entries_posted_by_idx ON journal_entries (posted_by)');

        // PostgreSQL gets the constraints above only; its guards are not written yet.
        if (! $sqlite) {
            return;
        }

        $wrongBranch = 'NEW.branch_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM clinic_branches b
            WHERE b.clinic_id = NEW.clinic_id AND b.id = NEW.branch_id AND b.legal_entity_id = NEW.legal_entity_id)';
        foreach ([
            'retain' => ['DELETE', '1'],
            // INSERT OR REPLACE would otherwise remove a row without firing the delete guard.
            'replace' => ['INSERT', 'EXISTS (SELECT 1 FROM journal_entries WHERE id = NEW.id OR (clinic_id = NEW.clinic_id
                AND (journal_no = NEW.journal_no OR (source_module = NEW.source_module AND source_event_key = NEW.source_event_key)
                OR reversal_of_id = NEW.reversal_of_id)))'],
            'start' => ['INSERT', "NEW.status <> 'draft'"],
            'branch_new' => ['INSERT', $wrongBranch],
            'branch_edit' => ['UPDATE', "NEW.status = 'draft' AND {$wrongBranch}"],
            'identity' => ['UPDATE', 'OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.journal_no IS NOT NEW.journal_no
                OR OLD.source_module IS NOT NEW.source_module OR OLD.source_event_key IS NOT NEW.source_event_key
                OR OLD.created_by IS NOT NEW.created_by OR OLD.created_at IS NOT NEW.created_at OR OLD.reversal_of_id IS NOT NEW.reversal_of_id'],
            'final' => ['UPDATE', "OLD.status = 'reversed'"],
            'moves' => ['UPDATE', "OLD.status = 'posted' AND NEW.status <> 'reversed'"],
            'frozen' => ['UPDATE', "OLD.status <> 'draft' AND (OLD.legal_entity_id IS NOT NEW.legal_entity_id OR OLD.branch_id IS NOT NEW.branch_id
                OR OLD.accounting_date IS NOT NEW.accounting_date OR OLD.currency_code IS NOT NEW.currency_code
                OR OLD.description IS NOT NEW.description OR OLD.posted_by IS NOT NEW.posted_by OR OLD.posted_at IS NOT NEW.posted_at)"],
            'unposted' => ['UPDATE', "OLD.status <> 'posted' AND NEW.status = 'posted'"],
        ] as $name => [$event, $condition]) {
            DB::unprepared("CREATE TRIGGER journal_entries_{$name} BEFORE {$event} ON journal_entries WHEN {$condition}
                BEGIN SELECT RAISE(ABORT, 'journal_entries_{$name}'); END");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_entries');
    }
};
