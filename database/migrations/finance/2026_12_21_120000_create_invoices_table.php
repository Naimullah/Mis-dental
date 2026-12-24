<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Patient invoices and their state history. An invoice starts as a draft and is never deleted. Clinic, branch, legal
 * entity, patient, currency and creator are fixed. Number, issue date, issuer, issue moment, locale and time zone are
 * set together at issue; from then on only the status changes. A voided draft has none of them; a voided issued invoice
 * keeps them. Allowed moves: draft to issued or void; issued to void, partly_paid, paid or credited; partly_paid and
 * paid among themselves and issued, or to credited; void and credited are final. Money is never negative, the grand
 * total is subtotal less discount plus tax, and no amount has more decimals than the currency. Events are append-only
 * and follow one another. Times are UTC text `Y-m-d H:i:s`. Rules that read other tables' state (registered legal
 * entity, patient visible to the branch, numbering) live in the service. The SQL is literal. SQLite only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Invoices currently require SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE invoices (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id INTEGER NOT NULL,
                legal_entity_id INTEGER NOT NULL,
                patient_id INTEGER NOT NULL,
                invoice_no VARCHAR(40) NULL CHECK (invoice_no IS NULL OR (typeof(invoice_no) = 'text'
                    AND length(invoice_no) BETWEEN 1 AND 40 AND instr(invoice_no, char(0)) = 0 AND trim(invoice_no) = invoice_no)),
                issue_date TEXT NULL CHECK (issue_date IS NULL OR (typeof(issue_date) = 'text' AND date(issue_date, '+0 days') IS issue_date)),
                due_date TEXT NULL CHECK (due_date IS NULL OR (typeof(due_date) = 'text' AND date(due_date, '+0 days') IS due_date)),
                currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                status VARCHAR(40) NOT NULL DEFAULT 'draft'
                    CHECK (typeof(status) = 'text' AND status IN ('draft', 'issued', 'partly_paid', 'paid', 'void', 'credited')),
                subtotal_snapshot NUMERIC(19,4) NOT NULL DEFAULT 0 CHECK (typeof(subtotal_snapshot) IN ('integer', 'real')
                    AND subtotal_snapshot >= 0 AND subtotal_snapshot <= 99999999999.9999),
                discount_total_snapshot NUMERIC(19,4) NOT NULL DEFAULT 0 CHECK (typeof(discount_total_snapshot) IN ('integer', 'real')
                    AND discount_total_snapshot >= 0 AND discount_total_snapshot <= 99999999999.9999),
                tax_total_snapshot NUMERIC(19,4) NOT NULL DEFAULT 0 CHECK (typeof(tax_total_snapshot) IN ('integer', 'real')
                    AND tax_total_snapshot >= 0 AND tax_total_snapshot <= 99999999999.9999),
                grand_total_snapshot NUMERIC(19,4) NOT NULL DEFAULT 0 CHECK (typeof(grand_total_snapshot) IN ('integer', 'real')
                    AND grand_total_snapshot >= 0 AND grand_total_snapshot <= 99999999999.9999),
                notes TEXT NULL CHECK (notes IS NULL OR (typeof(notes) = 'text' AND length(notes) BETWEEN 1 AND 8000
                    AND instr(notes, char(0)) = 0 AND length(trim(notes, char(9, 10, 11, 12, 13, 32, 160))) > 0)),
                issued_by INTEGER NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                issued_at TEXT NULL CHECK (issued_at IS NULL OR (typeof(issued_at) = 'text'
                    AND strftime('%Y-%m-%d %H:%M:%S', issued_at, '+0 seconds') IS issued_at)),
                issue_locale_code VARCHAR(20) NULL REFERENCES locales(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                issue_time_zone VARCHAR(64) NULL CHECK (issue_time_zone IS NULL OR (typeof(issue_time_zone) = 'text'
                    AND length(issue_time_zone) BETWEEN 1 AND 64 AND instr(issue_time_zone, char(0)) = 0)),
                created_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_at TEXT NOT NULL CHECK (typeof(created_at) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', created_at, '+0 seconds') IS created_at),
                updated_at TEXT NOT NULL CHECK (typeof(updated_at) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', updated_at, '+0 seconds') IS updated_at),
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, legal_entity_id) REFERENCES clinic_legal_entities(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, patient_id) REFERENCES patients(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (clinic_id, invoice_no),
                UNIQUE (clinic_id, id),
                CHECK (discount_total_snapshot <= subtotal_snapshot),
                CHECK (abs(grand_total_snapshot - (subtotal_snapshot - discount_total_snapshot + tax_total_snapshot)) < 0.00005),
                CHECK (
                    (invoice_no IS NULL AND issue_date IS NULL AND issued_by IS NULL AND issued_at IS NULL
                        AND issue_locale_code IS NULL AND issue_time_zone IS NULL)
                    OR (invoice_no IS NOT NULL AND issue_date IS NOT NULL AND issued_by IS NOT NULL AND issued_at IS NOT NULL
                        AND issue_locale_code IS NOT NULL AND issue_time_zone IS NOT NULL)
                ),
                CHECK (status <> 'draft' OR invoice_no IS NULL),
                CHECK (status NOT IN ('issued', 'partly_paid', 'paid', 'credited') OR (invoice_no IS NOT NULL AND grand_total_snapshot > 0)),
                CHECK (due_date IS NULL OR issue_date IS NULL OR due_date >= issue_date)
            );
            CREATE INDEX invoices_branch ON invoices (clinic_id, branch_id, status);
            CREATE INDEX invoices_legal_entity ON invoices (clinic_id, legal_entity_id);
            CREATE INDEX invoices_patient ON invoices (clinic_id, patient_id);
            CREATE INDEX invoices_currency ON invoices (currency_code);
            CREATE INDEX invoices_locale ON invoices (issue_locale_code);
            CREATE INDEX invoices_issued_by ON invoices (issued_by);
            CREATE INDEX invoices_created_by ON invoices (created_by);

            CREATE TRIGGER invoices_start_as_draft BEFORE INSERT ON invoices
            WHEN NEW.status IS NOT 'draft'
            BEGIN SELECT RAISE(ABORT, 'An invoice starts as a draft'); END;

            CREATE TRIGGER invoices_insert_decimals BEFORE INSERT ON invoices
            WHEN EXISTS (SELECT 1 FROM currencies c WHERE c.code = NEW.currency_code AND (
                round(NEW.subtotal_snapshot, c.minor_units) <> NEW.subtotal_snapshot
                OR round(NEW.discount_total_snapshot, c.minor_units) <> NEW.discount_total_snapshot
                OR round(NEW.tax_total_snapshot, c.minor_units) <> NEW.tax_total_snapshot
                OR round(NEW.grand_total_snapshot, c.minor_units) <> NEW.grand_total_snapshot))
            BEGIN SELECT RAISE(ABORT, 'Invoice amounts have more decimals than the currency'); END;

            CREATE TRIGGER invoices_update_decimals BEFORE UPDATE OF subtotal_snapshot, discount_total_snapshot, tax_total_snapshot, grand_total_snapshot ON invoices
            WHEN EXISTS (SELECT 1 FROM currencies c WHERE c.code = NEW.currency_code AND (
                round(NEW.subtotal_snapshot, c.minor_units) <> NEW.subtotal_snapshot
                OR round(NEW.discount_total_snapshot, c.minor_units) <> NEW.discount_total_snapshot
                OR round(NEW.tax_total_snapshot, c.minor_units) <> NEW.tax_total_snapshot
                OR round(NEW.grand_total_snapshot, c.minor_units) <> NEW.grand_total_snapshot))
            BEGIN SELECT RAISE(ABORT, 'Invoice amounts have more decimals than the currency'); END;

            CREATE TRIGGER invoices_fixed BEFORE UPDATE ON invoices
            WHEN OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.branch_id IS NOT NEW.branch_id
                OR OLD.legal_entity_id IS NOT NEW.legal_entity_id OR OLD.patient_id IS NOT NEW.patient_id
                OR OLD.currency_code IS NOT NEW.currency_code OR OLD.created_by IS NOT NEW.created_by OR OLD.created_at IS NOT NEW.created_at
            BEGIN SELECT RAISE(ABORT, 'Invoice identity is fixed'); END;

            CREATE TRIGGER invoices_final BEFORE UPDATE ON invoices
            WHEN OLD.status IN ('void', 'credited')
            BEGIN SELECT RAISE(ABORT, 'A void or credited invoice never changes'); END;

            CREATE TRIGGER invoices_moves BEFORE UPDATE ON invoices
            WHEN OLD.status IS NOT NEW.status AND NOT (
                (OLD.status = 'draft' AND NEW.status IN ('issued', 'void'))
                OR (OLD.status = 'issued' AND NEW.status IN ('void', 'partly_paid', 'paid', 'credited'))
                OR (OLD.status = 'partly_paid' AND NEW.status IN ('issued', 'paid', 'credited'))
                OR (OLD.status = 'paid' AND NEW.status IN ('issued', 'partly_paid', 'credited'))
            )
            BEGIN SELECT RAISE(ABORT, 'Invalid invoice state change'); END;

            CREATE TRIGGER invoices_issued_frozen BEFORE UPDATE ON invoices
            WHEN OLD.status <> 'draft' AND (
                OLD.invoice_no IS NOT NEW.invoice_no OR OLD.issue_date IS NOT NEW.issue_date OR OLD.due_date IS NOT NEW.due_date
                OR OLD.subtotal_snapshot IS NOT NEW.subtotal_snapshot OR OLD.discount_total_snapshot IS NOT NEW.discount_total_snapshot
                OR OLD.tax_total_snapshot IS NOT NEW.tax_total_snapshot OR OLD.grand_total_snapshot IS NOT NEW.grand_total_snapshot
                OR OLD.notes IS NOT NEW.notes OR OLD.issued_by IS NOT NEW.issued_by OR OLD.issued_at IS NOT NEW.issued_at
                OR OLD.issue_locale_code IS NOT NEW.issue_locale_code OR OLD.issue_time_zone IS NOT NEW.issue_time_zone
            )
            BEGIN SELECT RAISE(ABORT, 'An issued invoice never changes'); END;

            CREATE TRIGGER invoices_leaving_draft BEFORE UPDATE ON invoices
            WHEN OLD.status = 'draft' AND NEW.status <> 'draft' AND (
                OLD.subtotal_snapshot IS NOT NEW.subtotal_snapshot OR OLD.discount_total_snapshot IS NOT NEW.discount_total_snapshot
                OR OLD.tax_total_snapshot IS NOT NEW.tax_total_snapshot OR OLD.grand_total_snapshot IS NOT NEW.grand_total_snapshot
                OR OLD.notes IS NOT NEW.notes OR (NEW.status = 'void' AND (OLD.due_date IS NOT NEW.due_date OR NEW.invoice_no IS NOT NULL))
            )
            BEGIN SELECT RAISE(ABORT, 'Issuing or voiding a draft changes no content'); END;

            CREATE TRIGGER invoices_no_delete BEFORE DELETE ON invoices
            BEGIN SELECT RAISE(ABORT, 'Invoices are never deleted'); END;

            CREATE TABLE invoice_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL,
                invoice_id INTEGER NOT NULL,
                from_status VARCHAR(40) NULL,
                to_status VARCHAR(40) NOT NULL,
                actor_id INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                occurred_at TEXT NOT NULL CHECK (typeof(occurred_at) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', occurred_at, '+0 seconds') IS occurred_at),
                reason TEXT NULL CHECK (reason IS NULL OR (typeof(reason) = 'text' AND length(reason) BETWEEN 1 AND 500
                    AND instr(reason, char(0)) = 0 AND length(trim(reason, char(9, 10, 11, 12, 13, 32, 160))) > 0)),
                FOREIGN KEY (clinic_id, invoice_id) REFERENCES invoices(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                CHECK (
                    (from_status IS NULL AND to_status = 'draft')
                    OR (from_status = 'draft' AND to_status IN ('issued', 'void'))
                    OR (from_status = 'issued' AND to_status IN ('void', 'partly_paid', 'paid', 'credited'))
                    OR (from_status = 'partly_paid' AND to_status IN ('issued', 'paid', 'credited'))
                    OR (from_status = 'paid' AND to_status IN ('issued', 'partly_paid', 'credited'))
                ),
                CHECK ((to_status = 'void') = (reason IS NOT NULL))
            );
            CREATE INDEX invoice_events_invoice ON invoice_events (clinic_id, invoice_id, id);
            CREATE INDEX invoice_events_actor ON invoice_events (actor_id);

            CREATE TRIGGER invoice_events_chain BEFORE INSERT ON invoice_events
            WHEN COALESCE((SELECT to_status FROM invoice_events WHERE invoice_id = NEW.invoice_id ORDER BY id DESC LIMIT 1), '') IS NOT COALESCE(NEW.from_status, '')
                OR NOT EXISTS (SELECT 1 FROM invoices WHERE id = NEW.invoice_id AND status = NEW.to_status)
            BEGIN SELECT RAISE(ABORT, 'Invoice events follow one another and match the invoice'); END;
            CREATE TRIGGER invoice_events_no_update BEFORE UPDATE ON invoice_events
            BEGIN SELECT RAISE(ABORT, 'Invoice events are never changed'); END;
            CREATE TRIGGER invoice_events_no_delete BEFORE DELETE ON invoice_events
            BEGIN SELECT RAISE(ABORT, 'Invoice events are retained'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('invoices')->exists() || DB::table('invoice_events')->exists()) {
            throw new RuntimeException('Cannot drop retained invoices.');
        }

        Schema::drop('invoice_events');
        Schema::drop('invoices');
    }
};
