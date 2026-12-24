<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Payment methods currently require SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE payment_methods (
                code VARCHAR(40) NOT NULL PRIMARY KEY CHECK (
                    typeof(code) = 'text' AND length(code) BETWEEN 1 AND 40 AND instr(code, char(0)) = 0
                    AND code GLOB '[A-Z]*' AND code NOT GLOB '*[^A-Z0-9_]*'
                ),
                english_name VARCHAR(160) NOT NULL CHECK (
                    typeof(english_name) = 'text' AND length(english_name) BETWEEN 1 AND 160
                    AND english_name = trim(english_name, char(9,10,11,12,13,32,160))
                    AND instr(english_name, char(0)) = 0
                ),
                is_active BOOLEAN NOT NULL CHECK (is_active IN (0, 1)),
                deleted_at TIMESTAMP NULL CHECK (deleted_at IS NULL OR (
                    is_active = 0 AND code NOT IN ('CASH', 'CARD', 'BANK_TRANSFER')
                    AND strftime('%Y-%m-%d %H:%M:%S', deleted_at, '+0 seconds') IS deleted_at
                ))
            ) WITHOUT ROWID;

            -- SQLite REPLACE can bypass delete triggers. Reject duplicate inserts before replacement.
            CREATE TRIGGER payment_methods_insert BEFORE INSERT ON payment_methods
            WHEN NEW.deleted_at IS NOT NULL OR EXISTS (SELECT 1 FROM payment_methods WHERE code = NEW.code)
            BEGIN SELECT RAISE(ABORT, 'Payment methods must be new and unarchived'); END;

            CREATE TRIGGER payment_methods_update BEFORE UPDATE ON payment_methods
            WHEN OLD.code IS NOT NEW.code
                OR ((OLD.deleted_at IS NOT NULL OR NEW.deleted_at IS NOT NULL) AND OLD.english_name IS NOT NEW.english_name)
                OR (OLD.deleted_at IS NOT NULL AND (NEW.deleted_at IS NOT NULL OR NEW.is_active <> 0))
            BEGIN SELECT RAISE(ABORT, 'Cannot change code or edit archived payment methods'); END;

            CREATE TRIGGER payment_methods_no_delete BEFORE DELETE ON payment_methods
            BEGIN SELECT RAISE(ABORT, 'Payment methods cannot be permanently deleted'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('payment_methods')->exists()) {
            throw new RuntimeException('Cannot drop retained payment methods.');
        }

        Schema::drop('payment_methods');
    }
};
