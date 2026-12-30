<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Credit notes against issued patient invoices. The invoice is never edited: a credit note is its own record. It starts
 * as a draft and takes its clinic, branch, patient and currency from an issued, partly paid or paid invoice. Allowed
 * moves: draft to approved or cancelled, approved to posted or cancelled; posted and cancelled are final, and no row is
 * ever deleted. The approver is never the creator. Notes that are not cancelled never add up to more than the invoice
 * total. It also guards two older tables: an invoice with a live credit note cannot be voided, and payments cannot be
 * allocated against money that a posted credit note took off. Times are UTC text `Y-m-d H:i:s`. SQLite only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Patient credit notes currently require SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE patient_credit_notes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id INTEGER NOT NULL,
                patient_id INTEGER NOT NULL,
                invoice_id INTEGER NOT NULL,
                credit_note_no VARCHAR(40) NOT NULL CHECK (typeof(credit_note_no) = 'text' AND length(credit_note_no) BETWEEN 1 AND 40
                    AND instr(credit_note_no, char(0)) = 0 AND trim(credit_note_no) = credit_note_no),
                amount NUMERIC(19,4) NOT NULL CHECK (typeof(amount) IN ('integer', 'real')
                    AND amount > 0 AND amount <= 99999999999.9999 AND round(amount, 4) = amount),
                currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                reason TEXT NULL CHECK (reason IS NULL OR (typeof(reason) = 'text' AND length(reason) BETWEEN 1 AND 500
                    AND instr(reason, char(0)) = 0 AND length(trim(reason, char(9, 10, 11, 12, 13, 32, 160))) > 0)),
                status VARCHAR(40) NOT NULL DEFAULT 'draft'
                    CHECK (typeof(status) = 'text' AND status IN ('draft', 'approved', 'posted', 'cancelled')),
                created_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                approved_by INTEGER NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                approved_at TEXT NULL CHECK (approved_at IS NULL OR (typeof(approved_at) = 'text'
                    AND strftime('%Y-%m-%d %H:%M:%S', approved_at, '+0 seconds') IS approved_at)),
                posted_by INTEGER NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                posted_at TEXT NULL CHECK (posted_at IS NULL OR (typeof(posted_at) = 'text'
                    AND strftime('%Y-%m-%d %H:%M:%S', posted_at, '+0 seconds') IS posted_at)),
                cancelled_by INTEGER NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                cancelled_at TEXT NULL CHECK (cancelled_at IS NULL OR (typeof(cancelled_at) = 'text'
                    AND strftime('%Y-%m-%d %H:%M:%S', cancelled_at, '+0 seconds') IS cancelled_at)),
                created_at TEXT NOT NULL CHECK (typeof(created_at) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', created_at, '+0 seconds') IS created_at),
                updated_at TEXT NOT NULL CHECK (typeof(updated_at) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', updated_at, '+0 seconds') IS updated_at),
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, invoice_id) REFERENCES invoices(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (clinic_id, credit_note_no),
                UNIQUE (clinic_id, id),
                CHECK ((approved_by IS NULL) = (approved_at IS NULL)),
                CHECK (status <> 'draft' OR approved_by IS NULL),
                CHECK (status NOT IN ('approved', 'posted') OR approved_by IS NOT NULL),
                CHECK (approved_by IS NULL OR approved_by <> created_by),
                CHECK ((status = 'posted') = (posted_by IS NOT NULL)),
                CHECK ((status = 'posted') = (posted_at IS NOT NULL)),
                CHECK ((status = 'cancelled') = (cancelled_by IS NOT NULL)),
                CHECK ((status = 'cancelled') = (cancelled_at IS NOT NULL))
            );
            CREATE INDEX patient_credit_notes_branch ON patient_credit_notes (clinic_id, branch_id, status);
            CREATE INDEX patient_credit_notes_patient ON patient_credit_notes (clinic_id, patient_id);
            CREATE INDEX patient_credit_notes_invoice ON patient_credit_notes (clinic_id, invoice_id);
            CREATE INDEX patient_credit_notes_currency ON patient_credit_notes (currency_code);
            CREATE INDEX patient_credit_notes_created_by ON patient_credit_notes (created_by);
            CREATE INDEX patient_credit_notes_approved_by ON patient_credit_notes (approved_by);
            CREATE INDEX patient_credit_notes_posted_by ON patient_credit_notes (posted_by);
            CREATE INDEX patient_credit_notes_cancelled_by ON patient_credit_notes (cancelled_by);

            CREATE TRIGGER patient_credit_notes_no_replace BEFORE INSERT ON patient_credit_notes
            WHEN EXISTS (SELECT 1 FROM patient_credit_notes WHERE id = NEW.id
                OR (clinic_id = NEW.clinic_id AND credit_note_no = NEW.credit_note_no))
            BEGIN SELECT RAISE(ABORT, 'The credit note number is already used'); END;

            CREATE TRIGGER patient_credit_notes_start_draft BEFORE INSERT ON patient_credit_notes
            WHEN NEW.status IS NOT 'draft'
            BEGIN SELECT RAISE(ABORT, 'A credit note starts as a draft'); END;

            CREATE TRIGGER patient_credit_notes_invoice_match BEFORE INSERT ON patient_credit_notes
            WHEN NOT EXISTS (SELECT 1 FROM invoices WHERE id = NEW.invoice_id AND clinic_id = NEW.clinic_id
                AND branch_id = NEW.branch_id AND patient_id = NEW.patient_id AND currency_code = NEW.currency_code
                AND status IN ('issued', 'partly_paid', 'paid'))
            BEGIN SELECT RAISE(ABORT, 'A credit note must match an issued invoice'); END;

            CREATE TRIGGER patient_credit_notes_fixed BEFORE UPDATE ON patient_credit_notes
            WHEN OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.branch_id IS NOT NEW.branch_id
                OR OLD.patient_id IS NOT NEW.patient_id OR OLD.invoice_id IS NOT NEW.invoice_id
                OR OLD.credit_note_no IS NOT NEW.credit_note_no OR OLD.currency_code IS NOT NEW.currency_code
                OR OLD.created_by IS NOT NEW.created_by OR OLD.created_at IS NOT NEW.created_at
            BEGIN SELECT RAISE(ABORT, 'Credit note identity is fixed'); END;

            CREATE TRIGGER patient_credit_notes_final BEFORE UPDATE ON patient_credit_notes
            WHEN OLD.status IN ('posted', 'cancelled')
            BEGIN SELECT RAISE(ABORT, 'A posted or cancelled credit note never changes'); END;

            CREATE TRIGGER patient_credit_notes_moves BEFORE UPDATE ON patient_credit_notes
            WHEN OLD.status IS NOT NEW.status AND NOT (
                (OLD.status = 'draft' AND NEW.status IN ('approved', 'cancelled'))
                OR (OLD.status = 'approved' AND NEW.status IN ('posted', 'cancelled'))
            )
            BEGIN SELECT RAISE(ABORT, 'Invalid credit note state change'); END;

            CREATE TRIGGER patient_credit_notes_content BEFORE UPDATE ON patient_credit_notes
            WHEN (OLD.amount IS NOT NEW.amount OR OLD.reason IS NOT NEW.reason) AND NOT (OLD.status = 'draft' AND NEW.status = 'draft')
            BEGIN SELECT RAISE(ABORT, 'Only a draft credit note can be edited'); END;

            CREATE TRIGGER patient_credit_notes_approval_kept BEFORE UPDATE ON patient_credit_notes
            WHEN OLD.status <> 'draft' AND (OLD.approved_by IS NOT NEW.approved_by OR OLD.approved_at IS NOT NEW.approved_at)
            BEGIN SELECT RAISE(ABORT, 'A credit note approval is retained'); END;

            CREATE TRIGGER patient_credit_notes_posting BEFORE UPDATE ON patient_credit_notes
            WHEN NEW.status = 'posted' AND NOT EXISTS (SELECT 1 FROM invoices WHERE id = NEW.invoice_id
                AND status IN ('issued', 'partly_paid', 'paid'))
            BEGIN SELECT RAISE(ABORT, 'This invoice takes no credit'); END;

            CREATE TRIGGER patient_credit_notes_insert_decimals BEFORE INSERT ON patient_credit_notes
            WHEN EXISTS (SELECT 1 FROM currencies c WHERE c.code = NEW.currency_code AND round(NEW.amount, c.minor_units) <> NEW.amount)
            BEGIN SELECT RAISE(ABORT, 'Credit note amount has more decimals than the currency'); END;
            CREATE TRIGGER patient_credit_notes_update_decimals BEFORE UPDATE OF amount ON patient_credit_notes
            WHEN EXISTS (SELECT 1 FROM currencies c WHERE c.code = NEW.currency_code AND round(NEW.amount, c.minor_units) <> NEW.amount)
            BEGIN SELECT RAISE(ABORT, 'Credit note amount has more decimals than the currency'); END;

            -- Sums use whole ten-thousandths, not binary fractions.
            CREATE TRIGGER patient_credit_notes_insert_limit BEFORE INSERT ON patient_credit_notes
            WHEN round(NEW.amount * 10000) + (
                    SELECT total(round(amount * 10000)) FROM patient_credit_notes
                    WHERE clinic_id = NEW.clinic_id AND invoice_id = NEW.invoice_id AND status <> 'cancelled'
                ) > (SELECT round(grand_total_snapshot * 10000) FROM invoices WHERE id = NEW.invoice_id)
            BEGIN SELECT RAISE(ABORT, 'Credit notes exceed the invoice total'); END;
            CREATE TRIGGER patient_credit_notes_update_limit BEFORE UPDATE ON patient_credit_notes
            WHEN NEW.status <> 'cancelled' AND round(NEW.amount * 10000) + (
                    SELECT total(round(amount * 10000)) FROM patient_credit_notes
                    WHERE clinic_id = NEW.clinic_id AND invoice_id = NEW.invoice_id AND status <> 'cancelled' AND id <> OLD.id
                ) > (SELECT round(grand_total_snapshot * 10000) FROM invoices WHERE id = NEW.invoice_id)
            BEGIN SELECT RAISE(ABORT, 'Credit notes exceed the invoice total'); END;

            CREATE TRIGGER patient_credit_notes_no_delete BEFORE DELETE ON patient_credit_notes
            BEGIN SELECT RAISE(ABORT, 'Credit notes are never deleted'); END;

            CREATE TRIGGER credit_notes_invoice_void BEFORE UPDATE OF status ON invoices
            WHEN NEW.status = 'void' AND EXISTS (SELECT 1 FROM patient_credit_notes
                WHERE clinic_id = OLD.clinic_id AND invoice_id = OLD.id AND status <> 'cancelled')
            BEGIN SELECT RAISE(ABORT, 'Invoice has credit notes'); END;

            CREATE TRIGGER credit_notes_allocation_insert BEFORE INSERT ON payment_allocations
            WHEN EXISTS (SELECT 1 FROM patient_credit_notes WHERE clinic_id = NEW.clinic_id AND invoice_id = NEW.invoice_id AND status = 'posted')
                AND round(NEW.applied_amount * 10000) + (
                    SELECT total(round(applied_amount * 10000)) FROM payment_allocations
                    WHERE clinic_id = NEW.clinic_id AND invoice_id = NEW.invoice_id
                ) + (
                    SELECT total(round(amount * 10000)) FROM patient_credit_notes
                    WHERE clinic_id = NEW.clinic_id AND invoice_id = NEW.invoice_id AND status = 'posted'
                ) > (SELECT round(grand_total_snapshot * 10000) FROM invoices WHERE id = NEW.invoice_id)
            BEGIN SELECT RAISE(ABORT, 'Allocation exceeds the amount left after credit notes'); END;
            -- A reduction is always allowed, so an allocation made before the credit can still be corrected downwards.
            CREATE TRIGGER credit_notes_allocation_update BEFORE UPDATE OF applied_amount ON payment_allocations
            WHEN NEW.applied_amount > OLD.applied_amount
                AND EXISTS (SELECT 1 FROM patient_credit_notes WHERE clinic_id = NEW.clinic_id AND invoice_id = NEW.invoice_id AND status = 'posted')
                AND round(NEW.applied_amount * 10000) + (
                    SELECT total(round(applied_amount * 10000)) FROM payment_allocations
                    WHERE clinic_id = NEW.clinic_id AND invoice_id = NEW.invoice_id AND id <> OLD.id
                ) + (
                    SELECT total(round(amount * 10000)) FROM patient_credit_notes
                    WHERE clinic_id = NEW.clinic_id AND invoice_id = NEW.invoice_id AND status = 'posted'
                ) > (SELECT round(grand_total_snapshot * 10000) FROM invoices WHERE id = NEW.invoice_id)
            BEGIN SELECT RAISE(ABORT, 'Allocation exceeds the amount left after credit notes'); END;
            SQL);
    }

    public function down(): void
    {
        if (Schema::hasTable('patient_credit_notes') && DB::table('patient_credit_notes')->exists()) {
            throw new RuntimeException('Cannot drop retained credit notes.');
        }

        foreach (['credit_notes_invoice_void', 'credit_notes_allocation_insert', 'credit_notes_allocation_update'] as $trigger) {
            DB::unprepared('DROP TRIGGER IF EXISTS '.$trigger);
        }
        Schema::dropIfExists('patient_credit_notes');
    }
};
