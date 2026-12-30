<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Invoice-level discounts; line discounts stay in invoice_items. A discount starts as requested and is written only
 * while its invoice is a draft. Allowed moves: requested to approved or rejected, approved to rejected (revoke). At most
 * one requested or approved discount per invoice. The approver is never the requester. Rows are archived, never deleted,
 * and an approved one is revoked before it can be archived. Times are UTC text `Y-m-d H:i:s`. Rules that read the lines
 * (amount, tax) live in the service. The SQL is literal. SQLite only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Discounts currently require SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE discounts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                invoice_id INTEGER NOT NULL,
                discount_type VARCHAR(40) NOT NULL CHECK (typeof(discount_type) = 'text' AND discount_type IN ('percentage', 'fixed')),
                discount_value NUMERIC(19,4) NOT NULL CHECK (typeof(discount_value) IN ('integer', 'real')
                    AND discount_value > 0 AND discount_value <= 99999999999.9999 AND round(discount_value, 4) = discount_value),
                applied_amount_snapshot NUMERIC(19,4) NOT NULL CHECK (typeof(applied_amount_snapshot) IN ('integer', 'real')
                    AND applied_amount_snapshot >= 0 AND applied_amount_snapshot <= 99999999999.9999),
                reason TEXT NULL CHECK (reason IS NULL OR (typeof(reason) = 'text' AND length(reason) BETWEEN 1 AND 500
                    AND instr(reason, char(0)) = 0 AND length(trim(reason, char(9, 10, 11, 12, 13, 32, 160))) > 0)),
                status VARCHAR(40) NOT NULL DEFAULT 'requested'
                    CHECK (typeof(status) = 'text' AND status IN ('requested', 'approved', 'rejected')),
                requested_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                approved_by INTEGER NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                approved_at TEXT NULL CHECK (approved_at IS NULL OR (typeof(approved_at) = 'text'
                    AND strftime('%Y-%m-%d %H:%M:%S', approved_at, '+0 seconds') IS approved_at)),
                created_at TEXT NOT NULL CHECK (typeof(created_at) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', created_at, '+0 seconds') IS created_at),
                updated_at TEXT NOT NULL CHECK (typeof(updated_at) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', updated_at, '+0 seconds') IS updated_at),
                deleted_at TEXT NULL CHECK (deleted_at IS NULL OR (typeof(deleted_at) = 'text'
                    AND strftime('%Y-%m-%d %H:%M:%S', deleted_at, '+0 seconds') IS deleted_at)),
                FOREIGN KEY (clinic_id, invoice_id) REFERENCES invoices(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (clinic_id, id),
                CHECK (discount_type <> 'percentage' OR discount_value <= 100),
                CHECK ((status = 'approved') = (approved_by IS NOT NULL)),
                CHECK ((status = 'approved') = (approved_at IS NOT NULL)),
                CHECK (approved_by IS NULL OR approved_by <> requested_by),
                CHECK (deleted_at IS NULL OR status <> 'approved')
            );
            CREATE INDEX discounts_invoice ON discounts (clinic_id, invoice_id, id);
            CREATE INDEX discounts_approved_by ON discounts (approved_by);
            CREATE INDEX discounts_requested_by ON discounts (requested_by);
            CREATE UNIQUE INDEX discounts_one_live ON discounts (invoice_id)
                WHERE status IN ('requested', 'approved') AND deleted_at IS NULL;

            CREATE TRIGGER discounts_start_requested BEFORE INSERT ON discounts
            WHEN NEW.status IS NOT 'requested' OR NEW.deleted_at IS NOT NULL
            BEGIN SELECT RAISE(ABORT, 'A discount starts as requested'); END;

            CREATE TRIGGER discounts_draft_insert BEFORE INSERT ON discounts
            WHEN (SELECT status FROM invoices WHERE id = NEW.invoice_id) IS NOT 'draft'
            BEGIN SELECT RAISE(ABORT, 'Discounts change only while the invoice is a draft'); END;
            CREATE TRIGGER discounts_draft_update BEFORE UPDATE ON discounts
            WHEN (SELECT status FROM invoices WHERE id = OLD.invoice_id) IS NOT 'draft'
            BEGIN SELECT RAISE(ABORT, 'Discounts change only while the invoice is a draft'); END;

            CREATE TRIGGER discounts_fixed BEFORE UPDATE ON discounts
            WHEN OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.invoice_id IS NOT NEW.invoice_id
                OR OLD.requested_by IS NOT NEW.requested_by OR OLD.created_at IS NOT NEW.created_at
            BEGIN SELECT RAISE(ABORT, 'Discount identity is fixed'); END;

            CREATE TRIGGER discounts_moves BEFORE UPDATE ON discounts
            WHEN OLD.status IS NOT NEW.status AND NOT (
                (OLD.status = 'requested' AND NEW.status IN ('approved', 'rejected'))
                OR (OLD.status = 'approved' AND NEW.status = 'rejected')
            )
            BEGIN SELECT RAISE(ABORT, 'Invalid discount state change'); END;

            CREATE TRIGGER discounts_content BEFORE UPDATE ON discounts
            WHEN (OLD.status <> 'requested' AND (OLD.discount_type IS NOT NEW.discount_type OR OLD.discount_value IS NOT NEW.discount_value
                    OR OLD.applied_amount_snapshot IS NOT NEW.applied_amount_snapshot OR OLD.reason IS NOT NEW.reason))
                OR (OLD.status = 'approved' AND NEW.status = 'approved')
            BEGIN SELECT RAISE(ABORT, 'A decided discount never changes'); END;

            CREATE TRIGGER discounts_archived BEFORE UPDATE ON discounts
            WHEN OLD.deleted_at IS NOT NULL AND (NEW.deleted_at IS NOT NULL OR OLD.status IS NOT NEW.status)
            BEGIN SELECT RAISE(ABORT, 'An archived discount can only be restored'); END;

            CREATE TRIGGER discounts_insert_decimals BEFORE INSERT ON discounts
            WHEN EXISTS (SELECT 1 FROM invoices i JOIN currencies c ON c.code = i.currency_code WHERE i.id = NEW.invoice_id AND (
                round(NEW.applied_amount_snapshot, c.minor_units) <> NEW.applied_amount_snapshot
                OR (NEW.discount_type = 'fixed' AND round(NEW.discount_value, c.minor_units) <> NEW.discount_value)))
            BEGIN SELECT RAISE(ABORT, 'Discount amounts have more decimals than the currency'); END;
            CREATE TRIGGER discounts_update_decimals BEFORE UPDATE ON discounts
            WHEN EXISTS (SELECT 1 FROM invoices i JOIN currencies c ON c.code = i.currency_code WHERE i.id = NEW.invoice_id AND (
                round(NEW.applied_amount_snapshot, c.minor_units) <> NEW.applied_amount_snapshot
                OR (NEW.discount_type = 'fixed' AND round(NEW.discount_value, c.minor_units) <> NEW.discount_value)))
            BEGIN SELECT RAISE(ABORT, 'Discount amounts have more decimals than the currency'); END;

            CREATE TRIGGER discounts_no_delete BEFORE DELETE ON discounts
            BEGIN SELECT RAISE(ABORT, 'Discounts are archived, never deleted'); END;
            SQL);
    }

    public function down(): void
    {
        if (Schema::hasTable('discounts') && DB::table('discounts')->exists()) {
            throw new RuntimeException('Cannot drop retained discounts.');
        }

        Schema::dropIfExists('discounts');
    }
};
