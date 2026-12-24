<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Items of a treatment plan: one clinic service for one diagnosis of the plan's patient, with an estimated fee in one
 * currency and a priority, plus the append-only history of each item's state. Times are UTC text `Y-m-d H:i:s`. An item
 * starts as proposed and moves only proposed to accepted or cancelled, accepted to done or cancelled; done and cancelled
 * are final. Service, fee, currency and priority change only while the item is proposed and its plan is a draft, and an
 * item is added only to a draft plan. Clinic, branch, patient, plan, diagnosis, creator and creation time never change.
 * The composite keys prove that the plan, the diagnosis and the clinic service belong to the same clinic, that the plan
 * and the diagnosis belong to the same patient, and that the item sits at the plan's branch. The fee may not have more
 * decimals than its currency allows, and all open items of one plan use one currency. No row is ever deleted (protected
 * evidence) and there is no soft delete. The diagnosis is sensitive and is never logged. Rules that need the clock, the
 * acting user or other clinical tables (diagnosis state, service active, plan state moves, who acts) live in the
 * service. This migration refuses PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Treatment plan items currently require SQLite.');
        }

        $stamp = static fn (string $c): string => "typeof({$c}) = 'text' AND strftime('%Y-%m-%d %H:%M:%S', {$c}, '+0 seconds') IS {$c}";
        $changed = static fn (array $columns): string => implode(' OR ', array_map(static fn (string $c): string => "OLD.{$c} IS NOT NEW.{$c}", $columns));
        $fixed = $changed(['id', 'clinic_id', 'branch_id', 'patient_id', 'plan_id', 'diagnosis_id', 'created_by', 'created_at']);
        $content = $changed(['clinic_service_id', 'estimated_fee', 'currency_code', 'priority']);
        $move = static fn (string $from, string $to): string => "(($from = 'proposed' AND $to IN ('accepted', 'cancelled'))"
            ." OR ($from = 'accepted' AND $to IN ('done', 'cancelled')))";
        $decimals = 'round(NEW.estimated_fee, (SELECT minor_units FROM currencies WHERE code = NEW.currency_code)) IS NOT NEW.estimated_fee';
        $otherCurrency = 'EXISTS (SELECT 1 FROM treatment_plan_items WHERE plan_id = NEW.plan_id AND id IS NOT NEW.id'
            ." AND status <> 'cancelled' AND currency_code <> NEW.currency_code)";
        $planIsDraft = "EXISTS (SELECT 1 FROM treatment_plans WHERE id = NEW.plan_id AND status = 'draft')";

        DB::unprepared(<<<SQL
            CREATE TABLE treatment_plan_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id INTEGER NOT NULL,
                patient_id INTEGER NOT NULL,
                plan_id INTEGER NOT NULL,
                diagnosis_id INTEGER NOT NULL,
                clinic_service_id INTEGER NOT NULL,
                estimated_fee NUMERIC(19,4) NOT NULL CHECK (typeof(estimated_fee) IN ('integer', 'real')
                    AND estimated_fee >= 0 AND estimated_fee <= 99999999999.9999),
                currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                priority SMALLINT NOT NULL CHECK (typeof(priority) = 'integer' AND priority BETWEEN 1 AND 99),
                status VARCHAR(40) NOT NULL CHECK (typeof(status) = 'text' AND status IN ('proposed', 'accepted', 'done', 'cancelled')),
                created_by INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                created_at TEXT NOT NULL CHECK ({$stamp('created_at')}),
                updated_at TEXT NOT NULL CHECK ({$stamp('updated_at')}),
                FOREIGN KEY (clinic_id, branch_id, plan_id) REFERENCES treatment_plans(clinic_id, branch_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, patient_id, plan_id) REFERENCES treatment_plans(clinic_id, patient_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, patient_id, diagnosis_id) REFERENCES diagnoses(clinic_id, patient_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, clinic_service_id) REFERENCES clinic_services(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (clinic_id, id),
                UNIQUE (clinic_id, plan_id, id),
                UNIQUE (clinic_id, patient_id, id)
            );
            CREATE INDEX treatment_plan_items_clinic ON treatment_plan_items (clinic_id);
            CREATE INDEX treatment_plan_items_plan ON treatment_plan_items (clinic_id, plan_id, priority);
            CREATE INDEX treatment_plan_items_diagnosis ON treatment_plan_items (clinic_id, diagnosis_id);
            CREATE INDEX treatment_plan_items_service ON treatment_plan_items (clinic_id, clinic_service_id);
            CREATE INDEX treatment_plan_items_currency ON treatment_plan_items (currency_code);
            CREATE INDEX treatment_plan_items_created_by ON treatment_plan_items (created_by);

            CREATE TRIGGER treatment_plan_items_guard_insert BEFORE INSERT ON treatment_plan_items
            WHEN NEW.status <> 'proposed'
            BEGIN SELECT RAISE(ABORT, 'A treatment plan item starts as proposed'); END;

            CREATE TRIGGER treatment_plan_items_plan_draft BEFORE INSERT ON treatment_plan_items
            WHEN NOT {$planIsDraft}
            BEGIN SELECT RAISE(ABORT, 'Items are added only to a draft treatment plan'); END;

            CREATE TRIGGER treatment_plan_items_decimals_insert BEFORE INSERT ON treatment_plan_items
            WHEN {$decimals}
            BEGIN SELECT RAISE(ABORT, 'The fee has more decimals than its currency allows'); END;

            CREATE TRIGGER treatment_plan_items_currency_insert BEFORE INSERT ON treatment_plan_items
            WHEN {$otherCurrency}
            BEGIN SELECT RAISE(ABORT, 'Items of one treatment plan use one currency'); END;

            CREATE TRIGGER treatment_plan_items_fixed BEFORE UPDATE ON treatment_plan_items
            WHEN {$fixed}
            BEGIN SELECT RAISE(ABORT, 'Treatment plan item identity is fixed'); END;

            CREATE TRIGGER treatment_plan_items_content_locked BEFORE UPDATE ON treatment_plan_items
            WHEN ({$content}) AND (OLD.status <> 'proposed' OR NOT EXISTS (SELECT 1 FROM treatment_plans WHERE id = OLD.plan_id AND status = 'draft'))
            BEGIN SELECT RAISE(ABORT, 'A treatment plan item is edited only while proposed in a draft plan'); END;

            CREATE TRIGGER treatment_plan_items_decimals_update BEFORE UPDATE ON treatment_plan_items
            WHEN ({$changed(['estimated_fee', 'currency_code'])}) AND {$decimals}
            BEGIN SELECT RAISE(ABORT, 'The fee has more decimals than its currency allows'); END;

            CREATE TRIGGER treatment_plan_items_currency_update BEFORE UPDATE ON treatment_plan_items
            WHEN OLD.currency_code IS NOT NEW.currency_code AND {$otherCurrency}
            BEGIN SELECT RAISE(ABORT, 'Items of one treatment plan use one currency'); END;

            CREATE TRIGGER treatment_plan_items_transition BEFORE UPDATE ON treatment_plan_items
            WHEN OLD.status <> NEW.status AND NOT {$move('OLD.status', 'NEW.status')}
            BEGIN SELECT RAISE(ABORT, 'This treatment plan item status change is not allowed'); END;

            CREATE TRIGGER treatment_plan_items_final BEFORE UPDATE ON treatment_plan_items
            WHEN OLD.status IN ('done', 'cancelled')
            BEGIN SELECT RAISE(ABORT, 'A finished treatment plan item is retained unchanged'); END;

            CREATE TRIGGER treatment_plan_items_no_delete BEFORE DELETE ON treatment_plan_items
            BEGIN SELECT RAISE(ABORT, 'Treatment plan items are retained'); END;

            CREATE TABLE treatment_plan_item_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id INTEGER NOT NULL,
                item_id INTEGER NOT NULL,
                from_status VARCHAR(40) NULL,
                to_status VARCHAR(40) NOT NULL,
                actor_id INTEGER NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                occurred_at TEXT NOT NULL CHECK ({$stamp('occurred_at')}),
                FOREIGN KEY (clinic_id, item_id) REFERENCES treatment_plan_items(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                CHECK (
                    (from_status IS NULL AND to_status = 'proposed')
                    OR (from_status IS NOT NULL AND {$move('from_status', 'to_status')})
                )
            );
            CREATE INDEX treatment_plan_item_events_item ON treatment_plan_item_events (clinic_id, item_id, id);
            CREATE INDEX treatment_plan_item_events_actor ON treatment_plan_item_events (actor_id);

            CREATE TRIGGER treatment_plan_item_events_chain BEFORE INSERT ON treatment_plan_item_events
            WHEN COALESCE((SELECT to_status FROM treatment_plan_item_events WHERE item_id = NEW.item_id ORDER BY id DESC LIMIT 1), '') IS NOT COALESCE(NEW.from_status, '')
            BEGIN SELECT RAISE(ABORT, 'Treatment plan item events follow one another'); END;
            CREATE TRIGGER treatment_plan_item_events_no_update BEFORE UPDATE ON treatment_plan_item_events
            BEGIN SELECT RAISE(ABORT, 'Treatment plan item events are never changed'); END;
            CREATE TRIGGER treatment_plan_item_events_no_delete BEFORE DELETE ON treatment_plan_item_events
            BEGIN SELECT RAISE(ABORT, 'Treatment plan item events are retained'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('treatment_plan_items')->exists() || DB::table('treatment_plan_item_events')->exists()) {
            throw new RuntimeException('Cannot drop retained treatment plan items.');
        }

        Schema::drop('treatment_plan_item_events');
        Schema::drop('treatment_plan_items');
    }
};
