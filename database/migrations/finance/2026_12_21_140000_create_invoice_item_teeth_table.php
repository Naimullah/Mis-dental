<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Invoice line teeth: which teeth of the shared catalog a typed (manual) invoice line covers. A billed procedure line
 * takes none; its teeth are the procedure's own. A pure link table keyed by line and tooth, with the clinic as tenant key
 * and the user and time that linked it. A tooth appears once per line. Links are added or removed only while the invoice
 * is a draft, are never edited, and are frozen afterwards. A line with links cannot be removed until they are (restrict).
 * Times are UTC text `Y-m-d H:i:s`. This migration refuses PostgreSQL. A later rebuild of invoice_items or invoices must
 * drop and recreate these triggers.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Invoice line teeth currently require SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE invoice_item_teeth (
                invoice_item_id INTEGER NOT NULL,
                tooth_id INTEGER NOT NULL REFERENCES teeth(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_at TEXT NOT NULL CHECK (typeof(created_at) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', created_at, '+0 seconds') IS created_at),
                PRIMARY KEY (invoice_item_id, tooth_id),
                FOREIGN KEY (clinic_id, invoice_item_id) REFERENCES invoice_items(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            );
            CREATE INDEX invoice_item_teeth_tooth ON invoice_item_teeth (tooth_id);
            CREATE INDEX invoice_item_teeth_clinic_item ON invoice_item_teeth (clinic_id, invoice_item_id);
            CREATE INDEX invoice_item_teeth_created_by ON invoice_item_teeth (created_by);

            CREATE TRIGGER invoice_item_teeth_insert BEFORE INSERT ON invoice_item_teeth
            WHEN NOT EXISTS (SELECT 1 FROM invoice_items l JOIN invoices i ON i.id = l.invoice_id WHERE l.clinic_id = NEW.clinic_id AND l.id = NEW.invoice_item_id AND i.status = 'draft')
            BEGIN SELECT RAISE(ABORT, 'Invoice line teeth change only while the invoice is a draft'); END;

            CREATE TRIGGER invoice_item_teeth_manual_only BEFORE INSERT ON invoice_item_teeth
            WHEN EXISTS (SELECT 1 FROM invoice_items l WHERE l.id = NEW.invoice_item_id AND l.procedure_id IS NOT NULL)
            BEGIN SELECT RAISE(ABORT, 'A billed procedure line takes its teeth from the procedure'); END;

            CREATE TRIGGER invoice_item_teeth_no_update BEFORE UPDATE ON invoice_item_teeth
            BEGIN SELECT RAISE(ABORT, 'An invoice line tooth link is never edited; remove it and add another'); END;

            CREATE TRIGGER invoice_item_teeth_delete BEFORE DELETE ON invoice_item_teeth
            WHEN NOT EXISTS (SELECT 1 FROM invoice_items l JOIN invoices i ON i.id = l.invoice_id WHERE l.clinic_id = OLD.clinic_id AND l.id = OLD.invoice_item_id AND i.status = 'draft')
            BEGIN SELECT RAISE(ABORT, 'Teeth of an issued or voided invoice are protected'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('invoice_item_teeth')->exists()) {
            throw new RuntimeException('Cannot drop retained invoice line teeth.');
        }

        Schema::drop('invoice_item_teeth');
    }
};
