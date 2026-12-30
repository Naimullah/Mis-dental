<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Table 168: payments of supplier bills. They open the partly paid and paid states of table 165. Nothing is deleted. */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        $stamp = $sqlite ? 'DATETIME' : 'TIMESTAMPTZ';
        $extra = $sqlite ? "CHECK (typeof(amount) IN ('integer','real') AND strftime('%Y-%m-%d %H:%M:%S',paid_at,'+0 days') IS paid_at)," : '';
        DB::statement(<<<SQL
            CREATE TABLE supplier_payments (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                supplier_invoice_id BIGINT NOT NULL,
                financial_account_id BIGINT NOT NULL,
                payment_no VARCHAR(40) NOT NULL CHECK (length(payment_no) BETWEEN 1 AND 40 AND payment_no=upper(trim(payment_no))),
                amount NUMERIC(19,4) NOT NULL CHECK (amount>0 AND amount<1000000000000000 AND round(amount,4)=amount),
                currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON DELETE RESTRICT,
                paid_at {$stamp} NOT NULL,
                status VARCHAR(40) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','posted','reversed')),
                journal_entry_id BIGINT,
                idempotency_key VARCHAR(80) NOT NULL CHECK (length(idempotency_key) BETWEEN 1 AND 80 AND idempotency_key=trim(idempotency_key)),
                {$extra}
                CHECK ((status='pending')=(journal_entry_id IS NULL)),
                UNIQUE (clinic_id,payment_no),
                UNIQUE (clinic_id,idempotency_key),
                UNIQUE (clinic_id,journal_entry_id),
                FOREIGN KEY (clinic_id,supplier_invoice_id) REFERENCES supplier_invoices(clinic_id,id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id,financial_account_id) REFERENCES financial_accounts(clinic_id,id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id,journal_entry_id) REFERENCES journal_entries(clinic_id,id) ON DELETE RESTRICT
            )
            SQL);
        foreach (['clinic_id', 'supplier_invoice_id', 'financial_account_id', 'currency_code', 'journal_entry_id'] as $column) {
            DB::statement("CREATE INDEX supplier_payments_{$column} ON supplier_payments ({$column})");
        }
        $this->invoiceGuard(true);
        foreach ($this->rules() as $name => [$table, $event, $condition]) {
            $this->guard($table, $name, $event, $condition);
        }
    }

    /** @return array<string,array{string,string,string}> */
    private function rules(): array
    {
        $match = 'j.clinic_id=NEW.clinic_id AND j.id=NEW.journal_entry_id';
        $journal = "EXISTS (SELECT 1 FROM journal_entries j
            JOIN financial_accounts a ON a.clinic_id=j.clinic_id AND a.id=NEW.financial_account_id
            WHERE {$match} AND j.status='posted' AND j.source_module='supplier_payments'
                AND j.source_event_key=CAST(NEW.id AS TEXT) AND j.currency_code=NEW.currency_code
                AND j.legal_entity_id=a.legal_entity_id AND j.branch_id IS NOT DISTINCT FROM a.branch_id
                AND (SELECT COUNT(*) FROM journal_entry_lines d WHERE d.clinic_id=j.clinic_id AND d.journal_entry_id=j.id)=2
                AND EXISTS (SELECT 1 FROM journal_entry_lines d JOIN chart_of_accounts c ON c.clinic_id=d.clinic_id AND c.id=d.account_id
                    WHERE d.clinic_id=j.clinic_id AND d.journal_entry_id=j.id AND d.credit=NEW.amount
                    AND d.financial_account_id=a.id AND c.account_class='asset')
                AND EXISTS (SELECT 1 FROM journal_entry_lines d JOIN chart_of_accounts c ON c.clinic_id=d.clinic_id AND c.id=d.account_id
                    WHERE d.clinic_id=j.clinic_id AND d.journal_entry_id=j.id AND d.debit=NEW.amount
                    AND d.financial_account_id IS NULL AND c.account_class IN ('expense','asset'))
                AND (SELECT COUNT(DISTINCT d.account_id) FROM journal_entry_lines d WHERE d.clinic_id=j.clinic_id AND d.journal_entry_id=j.id)=2)";
        $eligible = "EXISTS (SELECT 1 FROM supplier_invoices i
            JOIN financial_accounts a ON a.clinic_id=i.clinic_id AND a.id=NEW.financial_account_id
            JOIN currencies c ON c.code=i.currency_code
            WHERE i.clinic_id=NEW.clinic_id AND i.id=NEW.supplier_invoice_id AND i.status IN ('approved','partly_paid')
                AND i.currency_code=NEW.currency_code AND a.currency_code=i.currency_code
                AND a.is_active AND a.deleted_at IS NULL AND c.is_active AND round(NEW.amount,c.minor_units)=NEW.amount
                AND NEW.amount<=round(i.total_amount-(".$this->paid('i').'),4))';
        $identity = 'NEW.id<>OLD.id OR NEW.clinic_id<>OLD.clinic_id OR NEW.supplier_invoice_id<>OLD.supplier_invoice_id
            OR NEW.payment_no<>OLD.payment_no OR NEW.currency_code<>OLD.currency_code OR NEW.idempotency_key<>OLD.idempotency_key';
        $fixed = 'NEW.financial_account_id=OLD.financial_account_id AND NEW.amount=OLD.amount AND NEW.paid_at=OLD.paid_at';
        $mirror = "EXISTS (SELECT 1 FROM journal_entries j JOIN journal_entries r ON r.clinic_id=j.clinic_id AND r.reversal_of_id=j.id
            WHERE {$match} AND j.status='reversed' AND r.status='posted')";
        $replace = DB::getDriverName() === 'sqlite' ? ' OR EXISTS (SELECT 1 FROM supplier_payments p
            WHERE p.id=NEW.id OR (p.clinic_id=NEW.clinic_id AND (p.payment_no=NEW.payment_no OR p.idempotency_key=NEW.idempotency_key)))' : '';

        return [
            'supplier_payment_start' => ['supplier_payments', 'INSERT', "NEW.status<>'pending' OR NOT {$eligible}{$replace}"],
            'supplier_payment_retain' => ['supplier_payments', 'DELETE', 'TRUE'],
            'supplier_payment_change' => ['supplier_payments', 'UPDATE', "{$identity} OR NOT (
                (OLD.status='pending' AND NEW.status='pending' AND {$eligible})
                OR (OLD.status='pending' AND NEW.status='posted' AND {$fixed} AND {$eligible} AND {$journal})
                OR (OLD.status='posted' AND NEW.status='reversed' AND {$fixed} AND NEW.journal_entry_id=OLD.journal_entry_id AND {$mirror}))"],
            // An authorized payment reversal records its intent inside the same transaction before creating the mirror.
            'supplier_payment_reverse' => ['journal_entries', 'INSERT', "NEW.reversal_of_id IS NOT NULL AND EXISTS (
                SELECT 1 FROM supplier_payments p WHERE p.clinic_id=NEW.clinic_id AND p.journal_entry_id=NEW.reversal_of_id
                AND NOT EXISTS (SELECT 1 FROM audit_logs a WHERE a.clinic_id=p.clinic_id AND a.entity_type='supplier_payment'
                    AND a.entity_id=CAST(p.id AS TEXT) AND a.actor_id=NEW.created_by AND a.action='supplier_payment.reversed'))"],
        ];
    }

    private function paid(string $invoice): string
    {
        return "SELECT COALESCE(round(SUM(p.amount),4),0) FROM supplier_payments p WHERE p.clinic_id={$invoice}.clinic_id
            AND p.supplier_invoice_id={$invoice}.id AND p.status='posted'";
    }

    /** Table 166's change guard of supplier_invoices, extended only with settlement and with no void while money is paid. */
    private function invoiceGuard(bool $enabled): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $different = $sqlite ? 'IS NOT' : 'IS DISTINCT FROM';
        $changed = fn (array $columns): string => implode(' OR ', array_map(fn (string $column): string => "NEW.{$column} {$different} OLD.{$column}", $columns));
        $own = 'l.clinic_id = OLD.clinic_id AND l.supplier_invoice_id = OLD.id';
        $settle = '';
        $void = '';
        if ($enabled) {
            $paid = '('.$this->paid('OLD').')';
            $void = " AND {$paid} = 0";
            $settle = " OR (OLD.status IN ('approved','partly_paid','paid') AND {$paid} <= OLD.total_amount
                AND NEW.status = CASE WHEN {$paid} = 0 THEN 'approved' WHEN {$paid} = OLD.total_amount THEN 'paid' ELSE 'partly_paid' END)";
        }
        $invalid = "({$changed(['id', 'clinic_id', 'created_by', 'created_at'])})
            OR (NOT (OLD.status = 'draft' AND NEW.status = 'draft')
                AND ({$changed(['supplier_id', 'supplier_invoice_no', 'invoice_date', 'currency_code', 'total_amount'])}))
            OR NOT ((OLD.status = 'draft' AND NEW.status IN ('draft','approved','void'))
                OR (OLD.status = 'approved' AND NEW.status = 'void'{$void}){$settle})
            OR (({$changed(['approved_by'])}) AND NOT (OLD.status = 'draft' AND NEW.status = 'approved'))
            OR (({$changed(['supplier_id', 'currency_code'])}) AND EXISTS (SELECT 1 FROM supplier_invoice_items l WHERE {$own}))
            OR (OLD.status = 'draft' AND NEW.status = 'approved' AND (
                NEW.approved_by IS NULL
                OR NOT EXISTS (SELECT 1 FROM supplier_invoice_items l WHERE {$own})
                OR round(COALESCE((SELECT SUM(l.line_amount) FROM supplier_invoice_items l WHERE {$own}), 0), 4) <> NEW.total_amount
                OR EXISTS (SELECT 1 FROM supplier_invoice_items l
                    JOIN goods_receipt_items g ON g.clinic_id = l.clinic_id AND g.id = l.goods_receipt_item_id
                    JOIN goods_receipts r ON r.clinic_id = g.clinic_id AND r.id = g.goods_receipt_id
                    WHERE {$own} AND r.status <> 'posted')))";

        if ($sqlite) {
            DB::statement('DROP TRIGGER supplier_invoices_guard');
            DB::statement("CREATE TRIGGER supplier_invoices_guard BEFORE UPDATE ON supplier_invoices WHEN {$invalid}
                BEGIN SELECT RAISE(ABORT, 'Invalid supplier invoice change'); END");

            return;
        }
        DB::unprepared("CREATE OR REPLACE FUNCTION guard_supplier_invoices() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Supplier invoices are retained' USING ERRCODE = '23514';
                ELSIF TG_OP = 'INSERT' THEN
                    IF NEW.status <> 'draft' OR NEW.approved_by IS NOT NULL THEN
                        RAISE EXCEPTION 'Supplier invoices start as drafts' USING ERRCODE = '23514';
                    END IF;
                ELSIF {$invalid} THEN
                    RAISE EXCEPTION 'Invalid supplier invoice change' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            \$\$;");
    }

    private function guard(string $table, string $name, string $event, string $condition): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE TRIGGER {$name} BEFORE {$event} ON {$table} WHEN {$condition}
                BEGIN SELECT RAISE(ABORT,'{$name}'); END");
        } else {
            DB::statement("CREATE FUNCTION {$name}() RETURNS trigger LANGUAGE plpgsql AS \$\$
                BEGIN IF {$condition} THEN RAISE EXCEPTION '{$name}' USING ERRCODE='23514'; END IF; RETURN NEW; END; \$\$;");
            DB::statement("CREATE TRIGGER {$name} BEFORE {$event} ON {$table} FOR EACH ROW EXECUTE FUNCTION {$name}();");
        }
    }

    private function dropGuard(string $table, string $name): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement("DROP TRIGGER {$name}");
        } else {
            DB::statement("DROP TRIGGER {$name} ON {$table}");
            DB::statement("DROP FUNCTION {$name}()");
        }
    }

    public function down(): void
    {
        if (DB::table('supplier_payments')->exists()) {
            throw new RuntimeException('Supplier payment history must be retained.');
        }
        foreach ($this->rules() as $name => [$table]) {
            $this->dropGuard($table, $name);
        }
        $this->invoiceGuard(false);
        Schema::dropIfExists('supplier_payments');
    }
};
