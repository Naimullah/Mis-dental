<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Treatment plan item teeth: which teeth of the shared catalog a plan item covers. A pure link table keyed by item and
 * tooth, with the clinic as tenant key (a link can only join an item of its own clinic) and the user and time that added
 * it. The links are draft data only while the item is proposed and its plan is a draft: only then can one be added or
 * removed. Afterwards they are part of what the patient was offered and are frozen. A link is never edited or replaced.
 * Rules that need the acting user, the patient's state or the audit trail live in the service. Times are UTC text
 * `Y-m-d H:i:s`. This migration refuses PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Treatment plan item teeth currently require SQLite.');
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE treatment_plan_item_teeth (
                plan_item_id INTEGER NOT NULL,
                tooth_id INTEGER NOT NULL REFERENCES teeth(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_at TEXT NOT NULL CHECK (typeof(created_at) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', created_at, '+0 seconds') IS created_at),
                PRIMARY KEY (plan_item_id, tooth_id),
                FOREIGN KEY (clinic_id, plan_item_id) REFERENCES treatment_plan_items(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            );
            CREATE INDEX treatment_plan_item_teeth_tooth ON treatment_plan_item_teeth (tooth_id);
            CREATE INDEX treatment_plan_item_teeth_clinic_item ON treatment_plan_item_teeth (clinic_id, plan_item_id);
            CREATE INDEX treatment_plan_item_teeth_created_by ON treatment_plan_item_teeth (created_by);

            CREATE TRIGGER treatment_plan_item_teeth_insert BEFORE INSERT ON treatment_plan_item_teeth
            WHEN NOT EXISTS (SELECT 1 FROM treatment_plan_items i JOIN treatment_plans p ON p.clinic_id = i.clinic_id AND p.id = i.plan_id WHERE i.clinic_id = NEW.clinic_id AND i.id = NEW.plan_item_id AND i.status = 'proposed' AND p.status = 'draft')
            BEGIN SELECT RAISE(ABORT, 'Teeth are set only on a proposed item of a draft treatment plan'); END;

            CREATE TRIGGER treatment_plan_item_teeth_no_replace BEFORE INSERT ON treatment_plan_item_teeth
            WHEN EXISTS (SELECT 1 FROM treatment_plan_item_teeth WHERE plan_item_id = NEW.plan_item_id AND tooth_id = NEW.tooth_id)
            BEGIN SELECT RAISE(ABORT, 'A tooth appears once on a treatment plan item'); END;

            CREATE TRIGGER treatment_plan_item_teeth_no_update BEFORE UPDATE ON treatment_plan_item_teeth
            BEGIN SELECT RAISE(ABORT, 'A treatment plan item tooth link is never edited; remove it and add another'); END;

            CREATE TRIGGER treatment_plan_item_teeth_delete BEFORE DELETE ON treatment_plan_item_teeth
            WHEN NOT EXISTS (SELECT 1 FROM treatment_plan_items i JOIN treatment_plans p ON p.clinic_id = i.clinic_id AND p.id = i.plan_id WHERE i.clinic_id = OLD.clinic_id AND i.id = OLD.plan_item_id AND i.status = 'proposed' AND p.status = 'draft')
            BEGIN SELECT RAISE(ABORT, 'Teeth of a treatment plan item that left draft are protected'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('treatment_plan_item_teeth')->exists()) {
            throw new RuntimeException('Cannot drop retained treatment plan item teeth.');
        }

        Schema::drop('treatment_plan_item_teeth');
    }
};
