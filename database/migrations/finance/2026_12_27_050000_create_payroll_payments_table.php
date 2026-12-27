<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table 138: the one payment of a payroll. Rows are never deleted. The guards on payrolls and
 * doctor commission entries are widened so that reversing a payment can undo what it did.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        $amount = $sqlite ? "CHECK (typeof(amount) IN ('integer','real') AND round(amount,4) = amount)," : '';
        DB::statement(<<<SQL
            CREATE TABLE payroll_payments (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                payroll_id BIGINT NOT NULL,
                financial_account_id BIGINT NOT NULL,
                payment_no VARCHAR(40) NOT NULL CHECK (length(trim(payment_no)) > 0 AND length(payment_no) <= 40),
                amount NUMERIC(19,4) NOT NULL CHECK (amount > 0 AND amount < 1000000000000000),
                currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                status VARCHAR(40) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','posted','reversed')),
                paid_at TIMESTAMPTZ NOT NULL,
                journal_entry_id BIGINT NULL,
                idempotency_key VARCHAR(80) NOT NULL CHECK (length(trim(idempotency_key)) > 0 AND length(idempotency_key) <= 80),
                {$amount}
                UNIQUE (clinic_id, id),
                UNIQUE (clinic_id, payment_no),
                UNIQUE (clinic_id, idempotency_key),
                FOREIGN KEY (clinic_id, payroll_id) REFERENCES payrolls (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, financial_account_id) REFERENCES financial_accounts (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, journal_entry_id) REFERENCES journal_entries (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement("CREATE UNIQUE INDEX payroll_payments_one_live ON payroll_payments (clinic_id, payroll_id) WHERE status <> 'reversed'");
        DB::statement('CREATE INDEX payroll_payments_payroll_idx ON payroll_payments (clinic_id, payroll_id)');
        DB::statement('CREATE INDEX payroll_payments_lookup_idx ON payroll_payments (clinic_id, financial_account_id, currency_code, journal_entry_id)');

        // PostgreSQL gets the constraints above only; its guards are not written yet.
        if (! $sqlite) {
            return;
        }

        $account = 'NOT EXISTS (SELECT 1 FROM payrolls p
            JOIN payroll_periods r ON r.clinic_id = p.clinic_id AND r.id = p.period_id
            JOIN financial_accounts a ON a.clinic_id = p.clinic_id AND a.legal_entity_id = r.legal_entity_id
            WHERE p.clinic_id = NEW.clinic_id AND p.id = NEW.payroll_id AND a.id = NEW.financial_account_id AND a.currency_code = NEW.currency_code)';
        foreach ([
            'retain' => ['DELETE', '1'],
            // INSERT OR REPLACE would otherwise remove a row without firing the delete guard.
            'replace' => ['INSERT', "EXISTS (SELECT 1 FROM payroll_payments WHERE id = NEW.id OR (clinic_id = NEW.clinic_id
                AND (payment_no = NEW.payment_no OR idempotency_key = NEW.idempotency_key OR (payroll_id = NEW.payroll_id AND status <> 'reversed'))))"],
            'start' => ['INSERT', "NEW.status <> 'pending' OR NEW.journal_entry_id IS NOT NULL OR NOT EXISTS (SELECT 1 FROM payrolls p
                WHERE p.clinic_id = NEW.clinic_id AND p.id = NEW.payroll_id AND p.status = 'approved'
                AND p.currency_code = NEW.currency_code AND p.net_snapshot = NEW.amount)"],
            'account_new' => ['INSERT', $account],
            'account_edit' => ['UPDATE', "NEW.status <> 'reversed' AND {$account}"],
            'identity' => ['UPDATE', 'OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.payroll_id IS NOT NEW.payroll_id
                OR OLD.payment_no IS NOT NEW.payment_no OR OLD.amount IS NOT NEW.amount OR OLD.currency_code IS NOT NEW.currency_code
                OR OLD.idempotency_key IS NOT NEW.idempotency_key'],
            'final' => ['UPDATE', "OLD.status = 'reversed'"],
            'moves' => ['UPDATE', "OLD.status = 'posted' AND NEW.status <> 'reversed'"],
            // Table 143 may fill in the journal entry once, later.
            'frozen' => ['UPDATE', "(OLD.status <> 'pending' AND (OLD.financial_account_id IS NOT NEW.financial_account_id OR OLD.paid_at IS NOT NEW.paid_at))
                OR (OLD.journal_entry_id IS NOT NULL AND OLD.journal_entry_id IS NOT NEW.journal_entry_id)"],
            'post' => ['UPDATE', "OLD.status = 'pending' AND NEW.status = 'posted' AND NOT EXISTS (SELECT 1 FROM payrolls p
                WHERE p.clinic_id = NEW.clinic_id AND p.id = NEW.payroll_id AND p.status = 'approved')"],
        ] as $name => [$event, $condition]) {
            DB::unprepared("CREATE TRIGGER payroll_payments_{$name} BEFORE {$event} ON payroll_payments WHEN {$condition}
                BEGIN SELECT RAISE(ABORT, 'payroll_payments_{$name}'); END");
        }

        DB::unprepared("CREATE TRIGGER payroll_payments_hold BEFORE UPDATE ON payrolls
            WHEN NEW.status = 'reversed' AND OLD.status <> 'reversed' AND EXISTS (SELECT 1 FROM payroll_payments x
                WHERE x.clinic_id = OLD.clinic_id AND x.payroll_id = OLD.id AND x.status <> 'reversed')
            BEGIN SELECT RAISE(ABORT, 'payroll_payments_hold'); END");

        $this->payrollMoves("OR (OLD.status = 'paid' AND NEW.status = 'approved'
            AND EXISTS (SELECT 1 FROM payroll_payments x WHERE x.clinic_id = OLD.clinic_id AND x.payroll_id = OLD.id AND x.status = 'reversed')
            AND NOT EXISTS (SELECT 1 FROM payroll_payments x WHERE x.clinic_id = OLD.clinic_id AND x.payroll_id = OLD.id AND x.status = 'posted'))");
        $this->commissionMoves("OR (OLD.status='paid' AND NEW.status='approved' AND EXISTS (
            SELECT 1 FROM payroll_items i JOIN payroll_payments x ON x.clinic_id = i.clinic_id AND x.payroll_id = i.payroll_id
            WHERE i.clinic_id = OLD.clinic_id AND i.commission_entry_id = OLD.id AND x.status = 'reversed'
            AND NOT EXISTS (SELECT 1 FROM payroll_payments y WHERE y.clinic_id = x.clinic_id AND y.payroll_id = x.payroll_id AND y.status = 'posted')))");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS payroll_payments_hold');
            $this->payrollMoves('');
            $this->commissionMoves('');
        }
        Schema::dropIfExists('payroll_payments');
    }

    /**
     * Table 133's guard, with room for one more allowed move.
     *
     * @param  literal-string  $extra
     */
    private function payrollMoves(string $extra): void
    {
        DB::statement('DROP TRIGGER IF EXISTS payrolls_moves');
        DB::unprepared("CREATE TRIGGER payrolls_moves BEFORE UPDATE ON payrolls WHEN OLD.status <> NEW.status AND NOT (
            (OLD.status = 'draft' AND NEW.status IN ('approved','reversed'))
            OR (OLD.status = 'approved' AND NEW.status IN ('paid','reversed'))
            OR (OLD.status = 'paid' AND NEW.status = 'reversed') {$extra})
            BEGIN SELECT RAISE(ABORT, 'payrolls_moves'); END");
    }

    /**
     * Table 131's guard, with room for one more allowed move.
     *
     * @param  literal-string  $extra
     */
    private function commissionMoves(string $extra): void
    {
        DB::statement('DROP TRIGGER IF EXISTS commission_workflow');
        DB::unprepared("CREATE TRIGGER commission_workflow BEFORE UPDATE ON doctor_commission_entries WHEN
            OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.dentist_id IS NOT NEW.dentist_id
            OR OLD.contract_id IS NOT NEW.contract_id OR OLD.procedure_id IS NOT NEW.procedure_id
            OR OLD.payment_allocation_id IS NOT NEW.payment_allocation_id OR OLD.branch_id IS NOT NEW.branch_id
            OR OLD.basis_amount IS NOT NEW.basis_amount OR OLD.rate_percent IS NOT NEW.rate_percent
            OR OLD.earned_amount IS NOT NEW.earned_amount OR OLD.currency_code IS NOT NEW.currency_code
            OR OLD.accrued_on IS NOT NEW.accrued_on OR NOT (
            (OLD.status='accrued' AND NEW.status IN ('approved','reversed'))
            OR (OLD.status='approved' AND NEW.status IN ('paid','reversed'))
            OR (OLD.status='paid' AND NEW.status='reversed') {$extra})
            BEGIN SELECT RAISE(ABORT, 'commission_workflow'); END");
    }
};
