<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('The patient payment schema currently requires SQLite.');
        }

        // SQLite cannot add the direct clinic FK in place. Keep 086 and copy all four values atomically.
        DB::transaction(function (): void {
            DB::unprepared(<<<'SQL'
                CREATE TABLE account_balances_new (
                    clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                    financial_account_id BIGINT NOT NULL,
                    balance NUMERIC(19,4) NOT NULL DEFAULT 0 CHECK (
                        typeof(balance) IN ('integer','real') AND abs(balance) < 1000000000000000
                        AND round(balance, 4) = balance
                    ),
                    updated_at TIMESTAMPTZ NOT NULL CHECK (datetime(updated_at) IS NOT NULL),
                    PRIMARY KEY (clinic_id, financial_account_id),
                    FOREIGN KEY (clinic_id, financial_account_id) REFERENCES financial_accounts(clinic_id, id) ON DELETE RESTRICT
                ) WITHOUT ROWID;
                INSERT INTO account_balances_new (clinic_id, financial_account_id, balance, updated_at)
                    SELECT clinic_id, financial_account_id, balance, updated_at FROM account_balances;
                DROP TABLE account_balances;
                ALTER TABLE account_balances_new RENAME TO account_balances;

                CREATE TRIGGER balances_identity BEFORE UPDATE ON account_balances
                WHEN OLD.clinic_id IS NOT NEW.clinic_id OR OLD.financial_account_id IS NOT NEW.financial_account_id
                BEGIN SELECT RAISE(ABORT, 'Balance identity is fixed'); END;

                CREATE TRIGGER balances_retain BEFORE DELETE ON account_balances
                BEGIN SELECT RAISE(ABORT, 'Retain account balances'); END;

                CREATE TRIGGER balances_no_replace BEFORE INSERT ON account_balances
                WHEN EXISTS (SELECT 1 FROM account_balances
                    WHERE clinic_id = NEW.clinic_id AND financial_account_id = NEW.financial_account_id)
                BEGIN SELECT RAISE(ABORT, 'Cannot replace an account balance'); END;
                SQL);
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            if (DB::table('account_balances')->exists()) {
                throw new RuntimeException('Cannot remove protections from populated account balances.');
            }

            DB::unprepared(<<<'SQL'
                DROP TABLE account_balances;
                CREATE TABLE account_balances (
                    clinic_id INTEGER NOT NULL,
                    financial_account_id INTEGER NOT NULL,
                    balance NUMERIC(19,4) NOT NULL DEFAULT 0 CHECK (
                        typeof(balance) IN ('integer','real') AND abs(balance) < 1000000000000000
                        AND round(balance, 4) = balance
                    ),
                    updated_at TIMESTAMPTZ NOT NULL,
                    PRIMARY KEY (clinic_id, financial_account_id),
                    FOREIGN KEY (clinic_id, financial_account_id) REFERENCES financial_accounts(clinic_id, id)
                );
                SQL);
        });
    }
};
