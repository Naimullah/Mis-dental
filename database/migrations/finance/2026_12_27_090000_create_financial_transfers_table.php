<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table 144: money moved between two financial accounts of one legal entity. Rows are never
 * deleted. A pending transfer can change; a posted one can only be reversed.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        // SQLite would otherwise keep text in a numeric column.
        $numbers = $sqlite ? "CHECK (typeof(from_amount) IN ('integer','real') AND round(from_amount,4) = from_amount),
            CHECK (typeof(to_amount) IN ('integer','real') AND round(to_amount,4) = to_amount),
            CHECK (typeof(exchange_rate_snapshot) IN ('integer','real'))," : '';
        DB::statement(<<<SQL
            CREATE TABLE financial_transfers (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                transfer_no VARCHAR(40) NOT NULL CHECK (length(trim(transfer_no)) > 0 AND length(transfer_no) <= 40),
                from_account_id BIGINT NOT NULL,
                to_account_id BIGINT NOT NULL,
                from_amount NUMERIC(19,4) NOT NULL CHECK (from_amount > 0 AND from_amount < 1000000000000000),
                from_currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                to_amount NUMERIC(19,4) NOT NULL CHECK (to_amount > 0 AND to_amount < 1000000000000000),
                to_currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                exchange_rate_snapshot NUMERIC(20,10) NOT NULL CHECK (exchange_rate_snapshot > 0 AND exchange_rate_snapshot < 10000000000),
                journal_entry_id BIGINT NULL,
                status VARCHAR(40) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','posted','reversed')),
                transferred_at TIMESTAMPTZ NOT NULL,
                idempotency_key VARCHAR(160) NOT NULL CHECK (length(trim(idempotency_key)) > 0 AND length(idempotency_key) <= 160),
                {$numbers}
                CHECK (from_account_id <> to_account_id),
                CHECK (from_currency_code <> to_currency_code OR (from_amount = to_amount AND exchange_rate_snapshot = 1)),
                UNIQUE (clinic_id, id),
                UNIQUE (clinic_id, transfer_no),
                UNIQUE (clinic_id, idempotency_key),
                FOREIGN KEY (clinic_id, from_account_id) REFERENCES financial_accounts (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, to_account_id) REFERENCES financial_accounts (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, journal_entry_id) REFERENCES journal_entries (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        foreach (['from_account_id', 'to_account_id', 'journal_entry_id'] as $column) {
            DB::statement("CREATE INDEX financial_transfers_{$column}_idx ON financial_transfers (clinic_id, {$column})");
        }
        foreach (['from_currency_code', 'to_currency_code'] as $column) {
            DB::statement("CREATE INDEX financial_transfers_{$column}_idx ON financial_transfers ({$column})");
        }

        // PostgreSQL gets the constraints above only; its guards are not written yet.
        if (! $sqlite) {
            return;
        }

        $accounts = 'NOT EXISTS (SELECT 1 FROM financial_accounts f
            JOIN financial_accounts t ON t.clinic_id = f.clinic_id AND t.legal_entity_id = f.legal_entity_id
            WHERE f.clinic_id = NEW.clinic_id AND f.id = NEW.from_account_id AND t.id = NEW.to_account_id
                AND f.currency_code = NEW.from_currency_code AND t.currency_code = NEW.to_currency_code
                AND f.is_active = 1 AND f.deleted_at IS NULL AND t.is_active = 1 AND t.deleted_at IS NULL)';
        foreach ([
            'retain' => ['DELETE', '1'],
            // INSERT OR REPLACE would otherwise remove a row without firing the delete guard.
            'replace' => ['INSERT', 'EXISTS (SELECT 1 FROM financial_transfers WHERE id = NEW.id OR (clinic_id = NEW.clinic_id
                AND (transfer_no = NEW.transfer_no OR idempotency_key = NEW.idempotency_key)))'],
            'start' => ['INSERT', "NEW.status <> 'pending' OR NEW.journal_entry_id IS NOT NULL"],
            'accounts_new' => ['INSERT', $accounts],
            'accounts_edit' => ['UPDATE', "NEW.status <> 'reversed' AND {$accounts}"],
            'identity' => ['UPDATE', 'OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id
                OR OLD.transfer_no IS NOT NEW.transfer_no OR OLD.idempotency_key IS NOT NEW.idempotency_key'],
            'final' => ['UPDATE', "OLD.status = 'reversed'"],
            'moves' => ['UPDATE', "OLD.status = 'posted' AND NEW.status <> 'reversed'"],
            // Only a pending transfer's values change. A journal entry may be filled in once, later.
            'frozen' => ['UPDATE', "(OLD.status <> 'pending' OR NEW.status <> 'pending') AND (OLD.from_account_id IS NOT NEW.from_account_id
                OR OLD.to_account_id IS NOT NEW.to_account_id OR OLD.from_amount IS NOT NEW.from_amount OR OLD.to_amount IS NOT NEW.to_amount
                OR OLD.from_currency_code IS NOT NEW.from_currency_code OR OLD.to_currency_code IS NOT NEW.to_currency_code
                OR OLD.exchange_rate_snapshot IS NOT NEW.exchange_rate_snapshot OR OLD.transferred_at IS NOT NEW.transferred_at
                OR (OLD.journal_entry_id IS NOT NULL AND OLD.journal_entry_id IS NOT NEW.journal_entry_id))"],
        ] as $name => [$event, $condition]) {
            DB::unprepared("CREATE TRIGGER financial_transfers_{$name} BEFORE {$event} ON financial_transfers WHEN {$condition}
                BEGIN SELECT RAISE(ABORT, 'financial_transfers_{$name}'); END");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('financial_transfers') && DB::table('financial_transfers')->exists()) {
            throw new RuntimeException('Cannot drop retained transfers.');
        }
        Schema::dropIfExists('financial_transfers');
    }
};
