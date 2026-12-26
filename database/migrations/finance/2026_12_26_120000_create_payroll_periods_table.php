<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        // SQLite has no real DATE type: keep every stored value a plain Y-m-d so comparisons hold.
        $dates = $sqlite ? "CHECK (date(start_date,'+0 days') IS start_date AND date(end_date,'+0 days') IS end_date
            AND date(payment_due_on,'+0 days') IS payment_due_on)," : '';
        DB::statement(<<<SQL
            CREATE TABLE payroll_periods (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                legal_entity_id BIGINT NOT NULL,
                start_date DATE NOT NULL,
                end_date DATE NOT NULL,
                payment_due_on DATE NOT NULL,
                status VARCHAR(40) NOT NULL DEFAULT 'open' CHECK (status IN ('open','processing','closed')),
                deleted_at TIMESTAMP NULL,
                {$dates}
                CHECK (end_date >= start_date),
                CHECK (payment_due_on >= start_date),
                UNIQUE (clinic_id, id),
                FOREIGN KEY (clinic_id, legal_entity_id) REFERENCES clinic_legal_entities (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX payroll_periods_clinic_entity_idx ON payroll_periods (clinic_id, legal_entity_id)');

        // PostgreSQL gets the constraints above only; its guards are not written yet.
        if (! $sqlite) {
            return;
        }

        $overlap = 'NEW.deleted_at IS NULL AND EXISTS (SELECT 1 FROM payroll_periods p
            WHERE p.clinic_id = NEW.clinic_id AND p.legal_entity_id = NEW.legal_entity_id AND p.id IS NOT NEW.id
            AND p.deleted_at IS NULL AND p.start_date <= NEW.end_date AND p.end_date >= NEW.start_date)';
        $changed = implode(' OR ', array_map(
            fn (string $column): string => "OLD.{$column} IS NOT NEW.{$column}",
            ['legal_entity_id', 'start_date', 'end_date', 'payment_due_on', 'deleted_at'],
        ));

        foreach ([
            'retain' => ['DELETE', '1'],
            // INSERT OR REPLACE would otherwise remove a row without firing the delete guard.
            'replace' => ['INSERT', 'EXISTS (SELECT 1 FROM payroll_periods WHERE id = NEW.id)'],
            'start' => ['INSERT', "NEW.status <> 'open'"],
            'overlap_insert' => ['INSERT', $overlap],
            'overlap_update' => ['UPDATE', $overlap],
            'identity' => ['UPDATE', 'OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id'],
            'moves' => ['UPDATE', "OLD.status <> NEW.status AND (OLD.deleted_at IS NOT NULL OR NEW.deleted_at IS NOT NULL OR NOT (
                (OLD.status = 'open' AND NEW.status = 'processing')
                OR (OLD.status = 'processing' AND NEW.status IN ('open','closed'))))"],
            'frozen' => ['UPDATE', "(OLD.status <> 'open' OR NEW.status <> 'open') AND ({$changed})"],
        ] as $name => [$event, $condition]) {
            DB::unprepared("CREATE TRIGGER payroll_periods_{$name} BEFORE {$event} ON payroll_periods WHEN {$condition}
                BEGIN SELECT RAISE(ABORT, 'payroll_periods_{$name}'); END");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_periods');
    }
};
