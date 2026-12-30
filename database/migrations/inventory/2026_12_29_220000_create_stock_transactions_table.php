<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        $time = $sqlite ? 'TIMESTAMP' : 'TIMESTAMPTZ';
        $number = $sqlite
            ? "typeof(transaction_no) = 'text' AND instr(transaction_no, char(0)) = 0 AND transaction_no = trim(transaction_no, char(9,10,11,12,13,32))"
            : "transaction_no !~ '^[[:space:]]|[[:space:]]$'";
        DB::statement(<<<SQL
            CREATE TABLE stock_transactions (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                transaction_no VARCHAR(40) NOT NULL CHECK (length(transaction_no) BETWEEN 1 AND 40
                    AND transaction_no = upper(transaction_no) AND {$number}),
                transaction_type VARCHAR(40) NOT NULL CHECK (transaction_type IN
                    ('adjustment','goods_receipt','transfer_out','transfer_in','treatment_usage','reversal')),
                branch_id BIGINT NOT NULL,
                goods_receipt_id BIGINT,
                transfer_id BIGINT,
                treatment_usage_id BIGINT,
                posted_at {$time},
                posted_by BIGINT REFERENCES users(id) ON DELETE RESTRICT,
                reversal_of_id BIGINT,
                CHECK ((posted_at IS NULL) = (posted_by IS NULL)),
                CHECK ((transaction_type = 'goods_receipt') = (goods_receipt_id IS NOT NULL)),
                CHECK ((transaction_type IN ('transfer_out','transfer_in')) = (transfer_id IS NOT NULL)),
                CHECK ((transaction_type = 'treatment_usage') = (treatment_usage_id IS NOT NULL)),
                CHECK ((transaction_type = 'reversal') = (reversal_of_id IS NOT NULL)),
                CHECK (reversal_of_id IS NULL OR reversal_of_id <> id),
                UNIQUE (clinic_id, id),
                UNIQUE (clinic_id, transaction_no),
                UNIQUE (clinic_id, goods_receipt_id),
                UNIQUE (clinic_id, transfer_id, transaction_type),
                UNIQUE (clinic_id, treatment_usage_id),
                UNIQUE (clinic_id, reversal_of_id),
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, goods_receipt_id) REFERENCES goods_receipts(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, transfer_id) REFERENCES stock_transfers(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, treatment_usage_id) REFERENCES treatment_material_usages(clinic_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, reversal_of_id) REFERENCES stock_transactions(clinic_id, id) ON DELETE RESTRICT
            )
            SQL);
        foreach (['clinic_id', 'branch_id', 'goods_receipt_id', 'transfer_id', 'treatment_usage_id', 'posted_by', 'reversal_of_id'] as $column) {
            DB::statement("CREATE INDEX stock_transactions_{$column} ON stock_transactions ({$column})");
        }

        // Do not admit any source or posting until the line and balance rules are installed.
        $blocked = "NEW.transaction_type <> 'adjustment' OR NEW.posted_at IS NOT NULL OR NEW.posted_by IS NOT NULL";
        $immutable = 'OLD.posted_at IS NOT NULL OR NEW.id <> OLD.id OR NEW.clinic_id <> OLD.clinic_id
            OR NEW.branch_id <> OLD.branch_id OR NEW.transaction_type <> OLD.transaction_type';
        if ($sqlite) {
            foreach (['INSERT' => $blocked, 'UPDATE' => "$blocked OR $immutable", 'DELETE' => 'TRUE'] as $event => $condition) {
                DB::statement("CREATE TRIGGER stock_transactions_guard_{$event} BEFORE {$event} ON stock_transactions
                    WHEN {$condition} BEGIN SELECT RAISE(ABORT, 'Protected stock transaction'); END");
            }
            // REPLACE may remove a conflicting row without firing the DELETE trigger.
            foreach (['INSERT', 'UPDATE'] as $event) {
                $conflict = $event === 'INSERT'
                    ? 'id = NEW.id OR (clinic_id = NEW.clinic_id AND transaction_no = NEW.transaction_no)'
                    : 'id <> OLD.id AND clinic_id = NEW.clinic_id AND transaction_no = NEW.transaction_no';
                DB::statement("CREATE TRIGGER stock_transactions_conflict_{$event} BEFORE {$event} ON stock_transactions
                    WHEN EXISTS (SELECT 1 FROM stock_transactions WHERE {$conflict})
                    BEGIN SELECT RAISE(ABORT, 'UNIQUE constraint failed: stock_transactions.clinic_id, stock_transactions.transaction_no'); END");
            }

            return;
        }

        DB::statement(<<<SQL
            CREATE FUNCTION guard_stock_transaction() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF TG_OP = 'DELETE' OR {$blocked} OR (TG_OP = 'UPDATE' AND ({$immutable})) THEN
                    RAISE EXCEPTION 'Protected stock transaction' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END; \$\$
            SQL);
        DB::statement('CREATE TRIGGER stock_transactions_guard BEFORE INSERT OR UPDATE OR DELETE ON stock_transactions
            FOR EACH ROW EXECUTE FUNCTION guard_stock_transaction()');
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_transactions');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS guard_stock_transaction()');
        }
    }
};
