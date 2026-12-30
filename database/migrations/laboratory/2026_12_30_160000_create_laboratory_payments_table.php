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
        $stamp = $sqlite ? 'DATETIME' : 'TIMESTAMPTZ';
        $extra = $sqlite ? "CHECK (typeof(amount) IN ('integer','real') AND strftime('%Y-%m-%d %H:%M:%S',paid_at,'+0 days') IS paid_at)," : '';
        DB::statement(<<<SQL
            CREATE TABLE laboratory_payments (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                laboratory_invoice_id BIGINT NOT NULL,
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
                FOREIGN KEY (clinic_id,laboratory_invoice_id) REFERENCES laboratory_invoices(clinic_id,id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id,financial_account_id) REFERENCES financial_accounts(clinic_id,id) ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id,journal_entry_id) REFERENCES journal_entries(clinic_id,id) ON DELETE RESTRICT
            )
            SQL);
        foreach (['clinic_id', 'laboratory_invoice_id', 'financial_account_id', 'currency_code', 'journal_entry_id'] as $column) {
            DB::statement("CREATE INDEX laboratory_payments_{$column} ON laboratory_payments ({$column})");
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
            WHERE {$match} AND j.status='posted' AND j.source_module='laboratory_payments'
                AND j.source_event_key=CAST(NEW.id AS TEXT) AND j.currency_code=NEW.currency_code
                AND j.legal_entity_id=a.legal_entity_id AND j.branch_id IS NOT DISTINCT FROM a.branch_id
                AND (SELECT COUNT(*) FROM journal_entry_lines d WHERE d.clinic_id=j.clinic_id AND d.journal_entry_id=j.id)=2
                AND EXISTS (SELECT 1 FROM journal_entry_lines d JOIN chart_of_accounts c ON c.clinic_id=d.clinic_id AND c.id=d.account_id
                    WHERE d.clinic_id=j.clinic_id AND d.journal_entry_id=j.id AND d.credit=NEW.amount
                    AND d.financial_account_id=a.id AND c.account_class='asset')
                AND EXISTS (SELECT 1 FROM journal_entry_lines d JOIN chart_of_accounts c ON c.clinic_id=d.clinic_id AND c.id=d.account_id
                    WHERE d.clinic_id=j.clinic_id AND d.journal_entry_id=j.id AND d.debit=NEW.amount
                    AND d.financial_account_id IS NULL AND c.account_class='expense'))";
        $eligible = "EXISTS (SELECT 1 FROM laboratory_invoices i
            JOIN financial_accounts a ON a.clinic_id=i.clinic_id AND a.id=NEW.financial_account_id
            JOIN currencies c ON c.code=i.currency_code
            WHERE i.clinic_id=NEW.clinic_id AND i.id=NEW.laboratory_invoice_id AND i.status IN ('approved','partly_paid')
                AND i.currency_code=NEW.currency_code AND a.currency_code=i.currency_code
                AND a.is_active AND a.deleted_at IS NULL AND c.is_active AND round(NEW.amount,c.minor_units)=NEW.amount
                AND NEW.amount<=round(i.total_amount-(".$this->paid('i').'),4))';
        $identity = 'NEW.id<>OLD.id OR NEW.clinic_id<>OLD.clinic_id OR NEW.laboratory_invoice_id<>OLD.laboratory_invoice_id
            OR NEW.payment_no<>OLD.payment_no OR NEW.currency_code<>OLD.currency_code OR NEW.idempotency_key<>OLD.idempotency_key';
        $fixed = 'NEW.financial_account_id=OLD.financial_account_id AND NEW.amount=OLD.amount AND NEW.paid_at=OLD.paid_at';
        $mirror = "EXISTS (SELECT 1 FROM journal_entries j JOIN journal_entries r ON r.clinic_id=j.clinic_id AND r.reversal_of_id=j.id
            WHERE {$match} AND j.status='reversed' AND r.status='posted')";
        $replace = DB::getDriverName() === 'sqlite' ? ' OR EXISTS (SELECT 1 FROM laboratory_payments p
            WHERE p.id=NEW.id OR (p.clinic_id=NEW.clinic_id AND (p.payment_no=NEW.payment_no OR p.idempotency_key=NEW.idempotency_key)))' : '';

        return [
            'lab_payment_start' => ['laboratory_payments', 'INSERT', "NEW.status<>'pending' OR NOT {$eligible}{$replace}"],
            'lab_payment_retain' => ['laboratory_payments', 'DELETE', 'TRUE'],
            'lab_payment_change' => ['laboratory_payments', 'UPDATE', "{$identity} OR NOT (
                (OLD.status='pending' AND NEW.status='pending' AND {$eligible})
                OR (OLD.status='pending' AND NEW.status='posted' AND {$fixed} AND {$eligible} AND {$journal})
                OR (OLD.status='posted' AND NEW.status='reversed' AND {$fixed} AND NEW.journal_entry_id=OLD.journal_entry_id AND {$mirror}))"],
            // An authorized payment reversal records its intent inside the same transaction before creating the mirror.
            'lab_payment_reverse' => ['journal_entries', 'INSERT', "NEW.reversal_of_id IS NOT NULL AND EXISTS (
                SELECT 1 FROM laboratory_payments p WHERE p.clinic_id=NEW.clinic_id AND p.journal_entry_id=NEW.reversal_of_id
                AND NOT EXISTS (SELECT 1 FROM audit_logs a WHERE a.clinic_id=p.clinic_id AND a.entity_type='laboratory_payment'
                    AND a.entity_id=CAST(p.id AS TEXT) AND a.actor_id=NEW.created_by AND a.action='laboratory_payment.reversed'))"],
        ];
    }

    private function paid(string $invoice): string
    {
        return "SELECT COALESCE(round(SUM(p.amount),4),0) FROM laboratory_payments p WHERE p.clinic_id={$invoice}.clinic_id
            AND p.laboratory_invoice_id={$invoice}.id AND p.status='posted'";
    }

    /** Preserve the original approval, identity and void rules, extending only settlement transitions. */
    private function invoiceGuard(bool $enabled): void
    {
        $fixed = 'NEW.laboratory_id=OLD.laboratory_id AND NEW.invoice_no=OLD.invoice_no AND NEW.issued_on=OLD.issued_on
            AND NEW.currency_code=OLD.currency_code AND NEW.total_amount=OLD.total_amount';
        $approval = 'NEW.approved_by IS NOT DISTINCT FROM OLD.approved_by';
        $settle = '';
        $void = '';
        if ($enabled) {
            $paid = '('.$this->paid('OLD').')';
            $void = " AND {$paid}=0";
            $settle = " OR (OLD.status IN ('approved','partly_paid','paid') AND {$fixed} AND {$approval}
                AND {$paid}<=OLD.total_amount AND NEW.status=CASE WHEN {$paid}=0 THEN 'approved'
                WHEN {$paid}=OLD.total_amount THEN 'paid' ELSE 'partly_paid' END)";
        }
        $invalid = "NEW.id<>OLD.id OR NEW.clinic_id<>OLD.clinic_id OR NEW.created_by<>OLD.created_by OR NEW.created_at<>OLD.created_at
            OR NOT ((OLD.status='draft' AND NEW.status='draft' AND {$approval})
                OR (OLD.status='draft' AND NEW.status='approved' AND {$fixed})
                OR (OLD.status IN ('draft','approved') AND NEW.status='void' AND {$fixed} AND {$approval}{$void}){$settle})";
        $this->dropGuard('laboratory_invoices', 'laboratory_invoices_guard', 'guard_laboratory_invoices');
        if (DB::getDriverName() === 'pgsql') {
            // The original PostgreSQL trigger covers all three operations.
            DB::statement("CREATE FUNCTION guard_laboratory_invoices() RETURNS trigger LANGUAGE plpgsql AS \$\$
                BEGIN
                    IF TG_OP='DELETE' OR (TG_OP='INSERT' AND (NEW.status<>'draft' OR NEW.approved_by IS NOT NULL))
                        OR (TG_OP='UPDATE' AND ({$invalid})) THEN RAISE EXCEPTION 'Invalid laboratory invoice change' USING ERRCODE='23514'; END IF;
                    RETURN NEW;
                END; \$\$;");
            DB::statement('CREATE TRIGGER laboratory_invoices_guard BEFORE INSERT OR UPDATE OR DELETE ON laboratory_invoices
                    FOR EACH ROW EXECUTE FUNCTION guard_laboratory_invoices();');
        } else {
            $this->guard('laboratory_invoices', 'laboratory_invoices_guard', 'UPDATE', $invalid);
        }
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

    private function dropGuard(string $table, string $name, ?string $function = null): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement("DROP TRIGGER {$name}");
        } else {
            DB::statement("DROP TRIGGER {$name} ON {$table}");
            DB::statement('DROP FUNCTION '.($function ?? $name).'()');
        }
    }

    public function down(): void
    {
        if (DB::table('laboratory_payments')->exists()) {
            throw new RuntimeException('Laboratory payment history must be retained.');
        }
        foreach ($this->rules() as $name => [$table]) {
            $this->dropGuard($table, $name);
        }
        $this->invoiceGuard(false);
        Schema::dropIfExists('laboratory_payments');
    }
};
