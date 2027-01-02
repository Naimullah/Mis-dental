<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Prescription items currently require SQLite.');
        }

        // NUMERIC(18,4) in whole ten-thousandths. SQLite REAL cannot retain all 18 digits.
        DB::unprepared(<<<'SQL'
            CREATE TABLE prescription_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id BIGINT NOT NULL REFERENCES clinics(id),
                prescription_id BIGINT NOT NULL,
                medicine_name_snapshot VARCHAR(220) NOT NULL CHECK (length(trim(medicine_name_snapshot)) BETWEEN 1 AND 220 AND length(medicine_name_snapshot) <= 220 AND instr(medicine_name_snapshot, char(0)) = 0),
                strength VARCHAR(160) NOT NULL CHECK (length(trim(strength)) > 0 AND length(strength) <= 160),
                dose VARCHAR(160) NOT NULL CHECK (length(trim(dose)) > 0 AND length(dose) <= 160),
                route VARCHAR(160) NOT NULL CHECK (length(trim(route)) > 0 AND length(route) <= 160),
                frequency VARCHAR(40) NOT NULL CHECK (length(trim(frequency)) > 0 AND length(frequency) <= 40),
                duration VARCHAR(160) NOT NULL CHECK (length(trim(duration)) > 0 AND length(duration) <= 160),
                quantity INTEGER NOT NULL CHECK (typeof(quantity) = 'integer' AND quantity BETWEEN 1 AND 999999999999999999),
                quantity_unit VARCHAR(40) NOT NULL CHECK (length(trim(quantity_unit)) > 0 AND length(quantity_unit) <= 40),
                instructions TEXT NOT NULL CHECK (length(trim(instructions, char(9,10,13,32))) > 0),
                FOREIGN KEY (clinic_id, prescription_id) REFERENCES prescriptions(clinic_id, id)
            );
            CREATE INDEX prescription_items_parent ON prescription_items(clinic_id, prescription_id);

            CREATE TRIGGER prescription_items_draft_insert BEFORE INSERT ON prescription_items
            WHEN EXISTS (SELECT 1 FROM prescription_items WHERE id = NEW.id)
              OR NOT EXISTS (SELECT 1 FROM prescriptions
                    WHERE clinic_id = NEW.clinic_id AND id = NEW.prescription_id AND status = 'draft')
            BEGIN SELECT RAISE(ABORT, 'A new item requires a draft prescription'); END;

            CREATE TRIGGER prescription_items_draft_update BEFORE UPDATE ON prescription_items
            WHEN NEW.id IS NOT OLD.id OR NEW.clinic_id IS NOT OLD.clinic_id OR NEW.prescription_id IS NOT OLD.prescription_id
              OR NOT EXISTS (SELECT 1 FROM prescriptions
                    WHERE clinic_id = OLD.clinic_id AND id = OLD.prescription_id AND status = 'draft')
            BEGIN SELECT RAISE(ABORT, 'Invalid prescription item change'); END;

            CREATE TRIGGER prescription_items_retain BEFORE DELETE ON prescription_items
            BEGIN SELECT RAISE(ABORT, 'Prescription items are retained'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('prescription_items')->exists()) {
            throw new RuntimeException('Cannot drop retained prescription items.');
        }
        Schema::dropIfExists('prescription_items');
    }
};
