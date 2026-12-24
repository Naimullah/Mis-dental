<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Invoice lines. A line is added, changed or removed only while its invoice is a draft. It is either a typed manual line
 * or a billed session procedure (performed or signed, same patient, branch and currency; quantity 1 at the actual fee,
 * fixed afterwards). A procedure is on at most one line of an invoice that is not void, and a billed procedure cannot be
 * marked entered in error. Money is never negative and has no more decimals than the invoice currency; the line total is
 * quantity x price - discount + tax within half a unit (exact rounding is the service's). The tax code belongs to the
 * service too: its country and period depend on other records. The SQL is literal. SQLite only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Invoice lines currently require SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE invoice_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                invoice_id INTEGER NOT NULL,
                procedure_id INTEGER NULL,
                description_snapshot TEXT NOT NULL CHECK (typeof(description_snapshot) = 'text' AND length(description_snapshot) BETWEEN 1 AND 255
                    AND instr(description_snapshot, char(0)) = 0 AND length(trim(description_snapshot, char(9, 10, 11, 12, 13, 32, 160))) > 0),
                quantity NUMERIC(18,4) NOT NULL CHECK (typeof(quantity) IN ('integer', 'real') AND quantity > 0 AND quantity <= 99999999.9999
                    AND round(quantity, 4) = quantity),
                unit_price_snapshot NUMERIC(19,4) NOT NULL CHECK (typeof(unit_price_snapshot) IN ('integer', 'real')
                    AND unit_price_snapshot >= 0 AND unit_price_snapshot <= 99999999999.9999),
                line_discount_snapshot NUMERIC(19,4) NOT NULL DEFAULT 0 CHECK (typeof(line_discount_snapshot) IN ('integer', 'real')
                    AND line_discount_snapshot >= 0 AND line_discount_snapshot <= 99999999999.9999),
                tax_code_id INTEGER NULL REFERENCES tax_codes(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                tax_amount_snapshot NUMERIC(19,4) NOT NULL DEFAULT 0 CHECK (typeof(tax_amount_snapshot) IN ('integer', 'real')
                    AND tax_amount_snapshot >= 0 AND tax_amount_snapshot <= 99999999999.9999),
                line_total_snapshot NUMERIC(19,4) NOT NULL CHECK (typeof(line_total_snapshot) IN ('integer', 'real')
                    AND line_total_snapshot >= 0 AND line_total_snapshot <= 99999999999.9999),
                created_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_at TEXT NOT NULL CHECK (typeof(created_at) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', created_at, '+0 seconds') IS created_at),
                updated_at TEXT NOT NULL CHECK (typeof(updated_at) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', updated_at, '+0 seconds') IS updated_at),
                FOREIGN KEY (clinic_id, invoice_id) REFERENCES invoices(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, procedure_id) REFERENCES session_procedures(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (clinic_id, id),
                CHECK (tax_code_id IS NOT NULL OR tax_amount_snapshot = 0),
                CHECK (line_total_snapshot >= tax_amount_snapshot)
            );
            CREATE INDEX invoice_items_invoice ON invoice_items (clinic_id, invoice_id, id);
            CREATE INDEX invoice_items_procedure ON invoice_items (clinic_id, procedure_id);
            CREATE INDEX invoice_items_tax_code ON invoice_items (tax_code_id);
            CREATE INDEX invoice_items_created_by ON invoice_items (created_by);

            CREATE TRIGGER invoice_items_draft_insert BEFORE INSERT ON invoice_items
            WHEN (SELECT status FROM invoices WHERE id = NEW.invoice_id) IS NOT 'draft'
            BEGIN SELECT RAISE(ABORT, 'Invoice lines change only while the invoice is a draft'); END;
            CREATE TRIGGER invoice_items_draft_update BEFORE UPDATE ON invoice_items
            WHEN (SELECT status FROM invoices WHERE id = OLD.invoice_id) IS NOT 'draft'
            BEGIN SELECT RAISE(ABORT, 'Invoice lines change only while the invoice is a draft'); END;
            CREATE TRIGGER invoice_items_draft_delete BEFORE DELETE ON invoice_items
            WHEN (SELECT status FROM invoices WHERE id = OLD.invoice_id) IS NOT 'draft'
            BEGIN SELECT RAISE(ABORT, 'Invoice lines change only while the invoice is a draft'); END;

            CREATE TRIGGER invoice_items_fixed BEFORE UPDATE ON invoice_items
            WHEN OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.invoice_id IS NOT NEW.invoice_id
                OR OLD.procedure_id IS NOT NEW.procedure_id OR OLD.created_by IS NOT NEW.created_by OR OLD.created_at IS NOT NEW.created_at
                OR (OLD.procedure_id IS NOT NULL AND (OLD.description_snapshot IS NOT NEW.description_snapshot
                    OR OLD.quantity IS NOT NEW.quantity OR OLD.unit_price_snapshot IS NOT NEW.unit_price_snapshot))
            BEGIN SELECT RAISE(ABORT, 'Invoice line identity and billed procedure values are fixed'); END;

            CREATE TRIGGER invoice_items_money_insert BEFORE INSERT ON invoice_items
            WHEN EXISTS (SELECT 1 FROM invoices i JOIN currencies c ON c.code = i.currency_code WHERE i.id = NEW.invoice_id AND (
                round(NEW.unit_price_snapshot, c.minor_units) <> NEW.unit_price_snapshot
                OR round(NEW.line_discount_snapshot, c.minor_units) <> NEW.line_discount_snapshot
                OR round(NEW.tax_amount_snapshot, c.minor_units) <> NEW.tax_amount_snapshot
                OR round(NEW.line_total_snapshot, c.minor_units) <> NEW.line_total_snapshot
                OR abs(NEW.line_total_snapshot - NEW.tax_amount_snapshot + NEW.line_discount_snapshot - NEW.quantity * NEW.unit_price_snapshot)
                    > CASE c.minor_units WHEN 0 THEN 0.5 WHEN 1 THEN 0.05 WHEN 2 THEN 0.005 WHEN 3 THEN 0.0005 ELSE 0.00005 END + 0.000001))
            BEGIN SELECT RAISE(ABORT, 'Invoice line amounts do not add up in the invoice currency'); END;
            CREATE TRIGGER invoice_items_money_update BEFORE UPDATE ON invoice_items
            WHEN EXISTS (SELECT 1 FROM invoices i JOIN currencies c ON c.code = i.currency_code WHERE i.id = NEW.invoice_id AND (
                round(NEW.unit_price_snapshot, c.minor_units) <> NEW.unit_price_snapshot
                OR round(NEW.line_discount_snapshot, c.minor_units) <> NEW.line_discount_snapshot
                OR round(NEW.tax_amount_snapshot, c.minor_units) <> NEW.tax_amount_snapshot
                OR round(NEW.line_total_snapshot, c.minor_units) <> NEW.line_total_snapshot
                OR abs(NEW.line_total_snapshot - NEW.tax_amount_snapshot + NEW.line_discount_snapshot - NEW.quantity * NEW.unit_price_snapshot)
                    > CASE c.minor_units WHEN 0 THEN 0.5 WHEN 1 THEN 0.05 WHEN 2 THEN 0.005 WHEN 3 THEN 0.0005 ELSE 0.00005 END + 0.000001))
            BEGIN SELECT RAISE(ABORT, 'Invoice line amounts do not add up in the invoice currency'); END;

            CREATE TRIGGER invoice_items_procedure_billable BEFORE INSERT ON invoice_items
            WHEN NEW.procedure_id IS NOT NULL AND NOT EXISTS (
                SELECT 1 FROM session_procedures p
                JOIN treatment_sessions s ON s.id = p.session_id
                JOIN invoices i ON i.id = NEW.invoice_id
                WHERE p.id = NEW.procedure_id AND p.clinic_id = NEW.clinic_id AND p.status IN ('performed', 'signed')
                    AND s.patient_id = i.patient_id AND s.branch_id = i.branch_id AND p.currency_code = i.currency_code
                    AND NEW.quantity = 1 AND NEW.unit_price_snapshot = p.actual_fee
            )
            BEGIN SELECT RAISE(ABORT, 'A billed procedure must be performed, of the invoice patient, branch and currency, once at its fee'); END;

            CREATE TRIGGER invoice_items_no_double_billing BEFORE INSERT ON invoice_items
            WHEN NEW.procedure_id IS NOT NULL AND EXISTS (
                SELECT 1 FROM invoice_items l JOIN invoices i ON i.id = l.invoice_id
                WHERE l.procedure_id = NEW.procedure_id AND i.status <> 'void'
            )
            BEGIN SELECT RAISE(ABORT, 'This procedure is already on an invoice'); END;

            CREATE TRIGGER session_procedures_billed_kept BEFORE UPDATE ON session_procedures
            WHEN NEW.status = 'entered_in_error' AND OLD.status <> 'entered_in_error' AND EXISTS (
                SELECT 1 FROM invoice_items l JOIN invoices i ON i.id = l.invoice_id
                WHERE l.procedure_id = OLD.id AND i.status <> 'void'
            )
            BEGIN SELECT RAISE(ABORT, 'A billed procedure cannot be marked entered in error'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('invoice_items')->exists()) {
            throw new RuntimeException('Cannot drop retained invoice lines.');
        }

        DB::unprepared('DROP TRIGGER IF EXISTS session_procedures_billed_kept;');
        Schema::drop('invoice_items');
    }
};
