<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Financial accounts: the cash boxes, bank accounts and similar accounts of a legal entity, optionally of one branch
 * (no branch means the whole legal entity). A description only: no balance and no movement. Clinic, legal entity,
 * branch, code, type, currency and creator are fixed after creation; the name, the identifier, the default,
 * negative-balance and active flags can change. The identifier is a secret and must be stored as a Laravel encrypted
 * payload (plain text is refused by the table). A code is unique in the clinic and never reused, even when archived.
 * At most one active default per clinic, legal entity, currency and branch scope. Rows are archived (`deleted_at`, forced
 * inactive and not default) and restored only as inactive; nothing is ever deleted and an archived row changes only by
 * being restored. Times are UTC text `Y-m-d H:i:s`. Rules that read other tables (branch and legal entity agree, the
 * entity is registered, the branch is open, the currency is active, later tables using the account) live in the
 * service: a trigger that reads `clinic_branches` would break later rebuilds of that table. This migration refuses
 * PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Financial accounts currently require SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE financial_accounts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                legal_entity_id INTEGER NOT NULL,
                branch_id INTEGER NULL,
                code VARCHAR(40) NOT NULL CHECK (
                    typeof(code) = 'text' AND length(code) BETWEEN 1 AND 40 AND instr(code, char(0)) = 0 AND code GLOB '[A-Z0-9]*' AND code NOT GLOB '*[^A-Z0-9_-]*'
                ),
                account_name VARCHAR(180) NOT NULL CHECK (
                    typeof(account_name) = 'text' AND length(account_name) BETWEEN 1 AND 180
                    AND length(trim(account_name, char(9,10,11,12,13,32,160))) > 0
                    AND instr(account_name, char(0)) = 0 AND instr(account_name, char(9)) = 0
                    AND instr(account_name, char(10)) = 0 AND instr(account_name, char(13)) = 0
                ),
                account_type VARCHAR(40) NOT NULL CHECK (typeof(account_type) = 'text' AND account_type IN ('cash', 'bank', 'mobile_wallet', 'card_settlement', 'other')),
                currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                account_identifier_encrypted TEXT NOT NULL CHECK (
                    typeof(account_identifier_encrypted) = 'text' AND length(account_identifier_encrypted) BETWEEN 40 AND 8000
                    AND account_identifier_encrypted GLOB 'eyJpdiI6*' AND account_identifier_encrypted NOT GLOB '*[^A-Za-z0-9+/=]*'
                ),
                is_default BOOLEAN NOT NULL DEFAULT 0 CHECK (is_default IN (0, 1)),
                allow_negative BOOLEAN NOT NULL DEFAULT 0 CHECK (allow_negative IN (0, 1)),
                is_active BOOLEAN NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
                created_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_at TEXT NOT NULL CHECK (
                    typeof(created_at) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', created_at, '+0 seconds') IS created_at
                ),
                updated_at TEXT NOT NULL CHECK (
                    typeof(updated_at) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', updated_at, '+0 seconds') IS updated_at
                ),
                deleted_at TEXT NULL CHECK (deleted_at IS NULL OR (
                    typeof(deleted_at) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', deleted_at, '+0 seconds') IS deleted_at
                )),
                FOREIGN KEY (clinic_id, legal_entity_id) REFERENCES clinic_legal_entities(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (clinic_id, code),
                UNIQUE (clinic_id, id),
                UNIQUE (clinic_id, legal_entity_id, id),
                CHECK (deleted_at IS NULL OR is_active = 0),
                CHECK (is_default = 0 OR is_active = 1)
            );
            CREATE INDEX financial_accounts_clinic ON financial_accounts (clinic_id);
            CREATE INDEX financial_accounts_legal_entity ON financial_accounts (clinic_id, legal_entity_id);
            CREATE INDEX financial_accounts_branch ON financial_accounts (clinic_id, branch_id);
            CREATE INDEX financial_accounts_currency ON financial_accounts (currency_code);
            CREATE INDEX financial_accounts_created_by ON financial_accounts (created_by);
            CREATE UNIQUE INDEX financial_accounts_one_default ON financial_accounts (clinic_id, legal_entity_id, currency_code, COALESCE(branch_id, 0)) WHERE is_default = 1;

            CREATE TRIGGER financial_accounts_guard_insert BEFORE INSERT ON financial_accounts
            WHEN NEW.deleted_at IS NOT NULL
            BEGIN SELECT RAISE(ABORT, 'A financial account is created active, never archived'); END;

            CREATE TRIGGER financial_accounts_fixed BEFORE UPDATE ON financial_accounts
            WHEN OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.legal_entity_id IS NOT NEW.legal_entity_id OR OLD.branch_id IS NOT NEW.branch_id
                OR OLD.code IS NOT NEW.code OR OLD.account_type IS NOT NEW.account_type OR OLD.currency_code IS NOT NEW.currency_code
                OR OLD.created_by IS NOT NEW.created_by OR OLD.created_at IS NOT NEW.created_at
            BEGIN SELECT RAISE(ABORT, 'Financial account identity is fixed'); END;

            CREATE TRIGGER financial_accounts_archived BEFORE UPDATE ON financial_accounts
            WHEN OLD.deleted_at IS NOT NULL AND (NEW.deleted_at IS NOT NULL OR NEW.is_active <> 0 OR OLD.account_name IS NOT NEW.account_name OR OLD.account_identifier_encrypted IS NOT NEW.account_identifier_encrypted
                OR OLD.is_default IS NOT NEW.is_default OR OLD.allow_negative IS NOT NEW.allow_negative OR OLD.is_active IS NOT NEW.is_active)
            BEGIN SELECT RAISE(ABORT, 'An archived financial account can only be restored, as inactive'); END;

            CREATE TRIGGER financial_accounts_no_delete BEFORE DELETE ON financial_accounts
            BEGIN SELECT RAISE(ABORT, 'Financial accounts are archived, never deleted'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('financial_accounts')->exists()) {
            throw new RuntimeException('Cannot drop retained financial accounts.');
        }

        Schema::drop('financial_accounts');
    }
};
