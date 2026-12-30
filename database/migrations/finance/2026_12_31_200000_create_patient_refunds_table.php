<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Refunds of posted patient payments. A refund returns either money of the payment that no invoice holds (no
 * `invoice_id`), or money the payment has on an invoice that posted credit notes made larger than what is owed. It takes
 * its clinic, patient and currency from the payment. Allowed moves: requested to approved or rejected, approved to paid
 * or rejected; paid and rejected are final, and no row is ever deleted. The approver is never the requester. Every
 * refund that is not rejected reserves its amount. It also guards two older tables: refunded money cannot be allocated,
 * an allocation on an invoice with a refund cannot be reduced, and a payment with a refund cannot be reversed. Times are
 * UTC text `Y-m-d H:i:s`. SQLite only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Patient refunds currently require SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE patient_refunds (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                patient_id INTEGER NOT NULL,
                payment_id INTEGER NOT NULL,
                invoice_id INTEGER NULL,
                financial_account_id INTEGER NOT NULL,
                refund_no VARCHAR(40) NOT NULL CHECK (typeof(refund_no) = 'text' AND length(refund_no) BETWEEN 1 AND 40
                    AND instr(refund_no, char(0)) = 0 AND trim(refund_no) = refund_no),
                amount NUMERIC(19,4) NOT NULL CHECK (typeof(amount) IN ('integer', 'real')
                    AND amount > 0 AND amount <= 99999999999.9999 AND round(amount, 4) = amount),
                currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                status VARCHAR(40) NOT NULL DEFAULT 'requested'
                    CHECK (typeof(status) = 'text' AND status IN ('requested', 'approved', 'paid', 'rejected')),
                reason TEXT NOT NULL CHECK (typeof(reason) = 'text' AND length(reason) BETWEEN 1 AND 500
                    AND instr(reason, char(0)) = 0 AND length(trim(reason, char(9, 10, 11, 12, 13, 32, 160))) > 0),
                requested_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                approved_by INTEGER NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                approved_at TEXT NULL CHECK (approved_at IS NULL OR (typeof(approved_at) = 'text'
                    AND strftime('%Y-%m-%d %H:%M:%S', approved_at, '+0 seconds') IS approved_at)),
                paid_by INTEGER NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                refunded_at TEXT NULL CHECK (refunded_at IS NULL OR (typeof(refunded_at) = 'text'
                    AND strftime('%Y-%m-%d %H:%M:%S', refunded_at, '+0 seconds') IS refunded_at)),
                rejected_by INTEGER NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                rejected_at TEXT NULL CHECK (rejected_at IS NULL OR (typeof(rejected_at) = 'text'
                    AND strftime('%Y-%m-%d %H:%M:%S', rejected_at, '+0 seconds') IS rejected_at)),
                idempotency_key VARCHAR(80) NOT NULL CHECK (typeof(idempotency_key) = 'text'
                    AND length(trim(idempotency_key)) BETWEEN 1 AND 80 AND length(idempotency_key) <= 80),
                created_at TEXT NOT NULL CHECK (typeof(created_at) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', created_at, '+0 seconds') IS created_at),
                updated_at TEXT NOT NULL CHECK (typeof(updated_at) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', updated_at, '+0 seconds') IS updated_at),
                FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, payment_id) REFERENCES patient_payments(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, invoice_id) REFERENCES invoices(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, financial_account_id) REFERENCES financial_accounts(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (clinic_id, refund_no),
                UNIQUE (clinic_id, idempotency_key),
                UNIQUE (clinic_id, id),
                CHECK ((approved_by IS NULL) = (approved_at IS NULL)),
                CHECK (status <> 'requested' OR approved_by IS NULL),
                CHECK (status NOT IN ('approved', 'paid') OR approved_by IS NOT NULL),
                CHECK (approved_by IS NULL OR approved_by <> requested_by),
                CHECK ((status = 'paid') = (paid_by IS NOT NULL)),
                CHECK ((status = 'paid') = (refunded_at IS NOT NULL)),
                CHECK ((status = 'rejected') = (rejected_by IS NOT NULL)),
                CHECK ((status = 'rejected') = (rejected_at IS NOT NULL))
            );
            CREATE INDEX patient_refunds_status ON patient_refunds (clinic_id, status);
            CREATE INDEX patient_refunds_patient ON patient_refunds (clinic_id, patient_id);
            CREATE INDEX patient_refunds_payment ON patient_refunds (clinic_id, payment_id);
            CREATE INDEX patient_refunds_invoice ON patient_refunds (clinic_id, invoice_id);
            CREATE INDEX patient_refunds_account ON patient_refunds (clinic_id, financial_account_id);
            CREATE INDEX patient_refunds_currency ON patient_refunds (currency_code);
            CREATE INDEX patient_refunds_requested_by ON patient_refunds (requested_by);
            CREATE INDEX patient_refunds_approved_by ON patient_refunds (approved_by);
            CREATE INDEX patient_refunds_paid_by ON patient_refunds (paid_by);
            CREATE INDEX patient_refunds_rejected_by ON patient_refunds (rejected_by);

            CREATE TRIGGER patient_refunds_no_replace BEFORE INSERT ON patient_refunds
            WHEN EXISTS (SELECT 1 FROM patient_refunds WHERE id = NEW.id
                OR (clinic_id = NEW.clinic_id AND (refund_no = NEW.refund_no OR idempotency_key = NEW.idempotency_key)))
            BEGIN SELECT RAISE(ABORT, 'The refund number or key is already used'); END;

            CREATE TRIGGER patient_refunds_start BEFORE INSERT ON patient_refunds
            WHEN NEW.status IS NOT 'requested'
            BEGIN SELECT RAISE(ABORT, 'A refund starts as requested'); END;

            CREATE TRIGGER patient_refunds_payment_match BEFORE INSERT ON patient_refunds
            WHEN NOT EXISTS (SELECT 1 FROM patient_payments WHERE id = NEW.payment_id AND clinic_id = NEW.clinic_id
                AND patient_id = NEW.patient_id AND currency_code = NEW.currency_code AND status = 'posted')
            BEGIN SELECT RAISE(ABORT, 'A refund must match a posted payment'); END;

            CREATE TRIGGER patient_refunds_invoice_match BEFORE INSERT ON patient_refunds
            WHEN NEW.invoice_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM payment_allocations
                WHERE clinic_id = NEW.clinic_id AND payment_id = NEW.payment_id AND invoice_id = NEW.invoice_id)
            BEGIN SELECT RAISE(ABORT, 'The payment is not allocated to this invoice'); END;

            CREATE TRIGGER patient_refunds_insert_account BEFORE INSERT ON patient_refunds
            WHEN NOT EXISTS (SELECT 1 FROM financial_accounts a JOIN patient_payments p ON p.clinic_id = a.clinic_id AND p.id = NEW.payment_id
                WHERE a.clinic_id = NEW.clinic_id AND a.id = NEW.financial_account_id AND a.currency_code = NEW.currency_code
                    AND (a.branch_id IS NULL OR a.branch_id = p.collected_at_branch_id))
            BEGIN SELECT RAISE(ABORT, 'The account does not match the refund'); END;
            CREATE TRIGGER patient_refunds_update_account BEFORE UPDATE OF financial_account_id ON patient_refunds
            WHEN NOT EXISTS (SELECT 1 FROM financial_accounts a JOIN patient_payments p ON p.clinic_id = a.clinic_id AND p.id = NEW.payment_id
                WHERE a.clinic_id = NEW.clinic_id AND a.id = NEW.financial_account_id AND a.currency_code = NEW.currency_code
                    AND (a.branch_id IS NULL OR a.branch_id = p.collected_at_branch_id))
            BEGIN SELECT RAISE(ABORT, 'The account does not match the refund'); END;

            CREATE TRIGGER patient_refunds_fixed BEFORE UPDATE ON patient_refunds
            WHEN OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.patient_id IS NOT NEW.patient_id
                OR OLD.payment_id IS NOT NEW.payment_id OR OLD.invoice_id IS NOT NEW.invoice_id
                OR OLD.refund_no IS NOT NEW.refund_no OR OLD.currency_code IS NOT NEW.currency_code
                OR OLD.requested_by IS NOT NEW.requested_by OR OLD.idempotency_key IS NOT NEW.idempotency_key
                OR OLD.created_at IS NOT NEW.created_at
            BEGIN SELECT RAISE(ABORT, 'Refund identity is fixed'); END;

            CREATE TRIGGER patient_refunds_final BEFORE UPDATE ON patient_refunds
            WHEN OLD.status IN ('paid', 'rejected')
            BEGIN SELECT RAISE(ABORT, 'A paid or rejected refund never changes'); END;

            CREATE TRIGGER patient_refunds_moves BEFORE UPDATE ON patient_refunds
            WHEN OLD.status IS NOT NEW.status AND NOT (
                (OLD.status = 'requested' AND NEW.status IN ('approved', 'rejected'))
                OR (OLD.status = 'approved' AND NEW.status IN ('paid', 'rejected'))
            )
            BEGIN SELECT RAISE(ABORT, 'Invalid refund state change'); END;

            CREATE TRIGGER patient_refunds_content BEFORE UPDATE ON patient_refunds
            WHEN (OLD.amount IS NOT NEW.amount OR OLD.reason IS NOT NEW.reason OR OLD.financial_account_id IS NOT NEW.financial_account_id)
                AND NOT (OLD.status = 'requested' AND NEW.status = 'requested')
            BEGIN SELECT RAISE(ABORT, 'Only a requested refund can be edited'); END;

            CREATE TRIGGER patient_refunds_approval_kept BEFORE UPDATE ON patient_refunds
            WHEN OLD.status <> 'requested' AND (OLD.approved_by IS NOT NEW.approved_by OR OLD.approved_at IS NOT NEW.approved_at)
            BEGIN SELECT RAISE(ABORT, 'A refund approval is retained'); END;

            CREATE TRIGGER patient_refunds_insert_decimals BEFORE INSERT ON patient_refunds
            WHEN EXISTS (SELECT 1 FROM currencies c WHERE c.code = NEW.currency_code AND round(NEW.amount, c.minor_units) <> NEW.amount)
            BEGIN SELECT RAISE(ABORT, 'Refund amount has more decimals than the currency'); END;
            CREATE TRIGGER patient_refunds_update_decimals BEFORE UPDATE OF amount ON patient_refunds
            WHEN EXISTS (SELECT 1 FROM currencies c WHERE c.code = NEW.currency_code AND round(NEW.amount, c.minor_units) <> NEW.amount)
            BEGIN SELECT RAISE(ABORT, 'Refund amount has more decimals than the currency'); END;
            SQL);

        // The limits, checked for a new row and for every change of a live one. Sums use whole ten-thousandths.
        foreach (['INSERT' => '', 'UPDATE' => 'AND r.id <> OLD.id'] as $operation => $other) {
            $live = "r.clinic_id = NEW.clinic_id AND r.status <> 'rejected' {$other}";
            DB::unprepared(<<<SQL
                CREATE TRIGGER patient_refunds_{$operation}_free_limit BEFORE {$operation} ON patient_refunds
                WHEN NEW.status <> 'rejected' AND NEW.invoice_id IS NULL AND round(NEW.amount * 10000) + (
                        SELECT total(round(r.amount * 10000)) FROM patient_refunds r
                        WHERE {$live} AND r.payment_id = NEW.payment_id AND r.invoice_id IS NULL
                    ) + (
                        SELECT total(round(applied_amount * 10000)) FROM payment_allocations
                        WHERE clinic_id = NEW.clinic_id AND payment_id = NEW.payment_id
                    ) > (SELECT round(amount * 10000) FROM patient_payments WHERE id = NEW.payment_id)
                BEGIN SELECT RAISE(ABORT, 'Refunds exceed the unallocated money'); END;

                CREATE TRIGGER patient_refunds_{$operation}_allocation_limit BEFORE {$operation} ON patient_refunds
                WHEN NEW.status <> 'rejected' AND NEW.invoice_id IS NOT NULL AND round(NEW.amount * 10000) + (
                        SELECT total(round(r.amount * 10000)) FROM patient_refunds r
                        WHERE {$live} AND r.payment_id = NEW.payment_id AND r.invoice_id = NEW.invoice_id
                    ) > (
                        SELECT total(round(applied_amount * 10000)) FROM payment_allocations
                        WHERE clinic_id = NEW.clinic_id AND payment_id = NEW.payment_id AND invoice_id = NEW.invoice_id
                    )
                BEGIN SELECT RAISE(ABORT, 'Refunds exceed what this payment put on the invoice'); END;

                CREATE TRIGGER patient_refunds_{$operation}_excess_limit BEFORE {$operation} ON patient_refunds
                WHEN NEW.status <> 'rejected' AND NEW.invoice_id IS NOT NULL AND round(NEW.amount * 10000) + (
                        SELECT total(round(r.amount * 10000)) FROM patient_refunds r WHERE {$live} AND r.invoice_id = NEW.invoice_id
                    ) > (
                        SELECT total(round(applied_amount * 10000)) FROM payment_allocations
                        WHERE clinic_id = NEW.clinic_id AND invoice_id = NEW.invoice_id
                    ) + (
                        SELECT total(round(amount * 10000)) FROM patient_credit_notes
                        WHERE clinic_id = NEW.clinic_id AND invoice_id = NEW.invoice_id AND status = 'posted'
                    ) - (SELECT round(grand_total_snapshot * 10000) FROM invoices WHERE id = NEW.invoice_id)
                BEGIN SELECT RAISE(ABORT, 'Refunds exceed the credit on the invoice'); END;
                SQL);
        }

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER patient_refunds_no_delete BEFORE DELETE ON patient_refunds
            BEGIN SELECT RAISE(ABORT, 'Refunds are never deleted'); END;

            CREATE TRIGGER refunds_payment_reversal BEFORE UPDATE OF status ON patient_payments
            WHEN NEW.status = 'reversed' AND EXISTS (SELECT 1 FROM patient_refunds
                WHERE clinic_id = OLD.clinic_id AND payment_id = OLD.id AND status <> 'rejected')
            BEGIN SELECT RAISE(ABORT, 'Payment has refunds'); END;

            CREATE TRIGGER refunds_allocation_insert BEFORE INSERT ON payment_allocations
            WHEN EXISTS (SELECT 1 FROM patient_refunds WHERE clinic_id = NEW.clinic_id AND payment_id = NEW.payment_id
                    AND invoice_id IS NULL AND status <> 'rejected')
                AND round(NEW.applied_amount * 10000) + (
                    SELECT total(round(applied_amount * 10000)) FROM payment_allocations
                    WHERE clinic_id = NEW.clinic_id AND payment_id = NEW.payment_id
                ) + (
                    SELECT total(round(amount * 10000)) FROM patient_refunds
                    WHERE clinic_id = NEW.clinic_id AND payment_id = NEW.payment_id AND invoice_id IS NULL AND status <> 'rejected'
                ) > (SELECT round(amount * 10000) FROM patient_payments WHERE id = NEW.payment_id)
            BEGIN SELECT RAISE(ABORT, 'Refunded money cannot be allocated'); END;
            CREATE TRIGGER refunds_allocation_increase BEFORE UPDATE OF applied_amount ON payment_allocations
            WHEN NEW.applied_amount > OLD.applied_amount
                AND EXISTS (SELECT 1 FROM patient_refunds WHERE clinic_id = NEW.clinic_id AND payment_id = NEW.payment_id
                    AND invoice_id IS NULL AND status <> 'rejected')
                AND round(NEW.applied_amount * 10000) + (
                    SELECT total(round(applied_amount * 10000)) FROM payment_allocations
                    WHERE clinic_id = NEW.clinic_id AND payment_id = NEW.payment_id AND id <> OLD.id
                ) + (
                    SELECT total(round(amount * 10000)) FROM patient_refunds
                    WHERE clinic_id = NEW.clinic_id AND payment_id = NEW.payment_id AND invoice_id IS NULL AND status <> 'rejected'
                ) > (SELECT round(amount * 10000) FROM patient_payments WHERE id = NEW.payment_id)
            BEGIN SELECT RAISE(ABORT, 'Refunded money cannot be allocated'); END;
            CREATE TRIGGER refunds_allocation_reduction BEFORE UPDATE OF applied_amount ON payment_allocations
            WHEN NEW.applied_amount < OLD.applied_amount AND EXISTS (SELECT 1 FROM patient_refunds
                WHERE clinic_id = OLD.clinic_id AND invoice_id = OLD.invoice_id AND status <> 'rejected')
            BEGIN SELECT RAISE(ABORT, 'An invoice with a refund keeps its allocations'); END;
            SQL);
    }

    public function down(): void
    {
        if (Schema::hasTable('patient_refunds') && DB::table('patient_refunds')->exists()) {
            throw new RuntimeException('Cannot drop retained refunds.');
        }

        foreach (['refunds_payment_reversal', 'refunds_allocation_insert', 'refunds_allocation_increase', 'refunds_allocation_reduction'] as $trigger) {
            DB::unprepared('DROP TRIGGER IF EXISTS '.$trigger);
        }
        Schema::dropIfExists('patient_refunds');
    }
};
