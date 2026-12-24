<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table 47: prices of a clinic service per currency for [effective_from, effective_to). Dates are UTC.
 * A price whose start date has arrived is history: an active one may only receive an end date, once.
 * Active periods of one service and currency never overlap.
 * The amount cap keeps every value exact in SQLite, which stores it as a floating point number.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        $formats = $sqlite ? <<<'SQL'
            CHECK (date(effective_from, '+0 days') IS effective_from),
            CHECK (effective_to IS NULL OR date(effective_to, '+0 days') IS effective_to),
            CHECK (typeof(unit_price) IN ('integer', 'real')),
            SQL : '';

        DB::statement(<<<SQL
            CREATE TABLE clinic_service_prices (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                clinic_service_id BIGINT NOT NULL,
                currency_code CHAR(3) NOT NULL REFERENCES currencies (code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                unit_price NUMERIC(18,4) NOT NULL CHECK (unit_price >= 0 AND unit_price <= 99999999999.9999),
                effective_from DATE NOT NULL,
                effective_to DATE NULL,
                is_active BOOLEAN NOT NULL DEFAULT TRUE,
                {$formats}
                CHECK (effective_to IS NULL OR effective_to > effective_from),
                FOREIGN KEY (clinic_id, clinic_service_id) REFERENCES clinic_services (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX clinic_service_prices_lookup_idx ON clinic_service_prices (clinic_id, clinic_service_id, currency_code, effective_from)');
        DB::statement('CREATE INDEX clinic_service_prices_currency_idx ON clinic_service_prices (currency_code)');

        $today = $sqlite ? "date('now')" : "(now() AT TIME ZONE 'UTC')::date";
        $distinct = $sqlite ? 'IS NOT' : 'IS DISTINCT FROM';
        $overlap = "NEW.is_active AND EXISTS (SELECT 1 FROM clinic_service_prices AS o
            WHERE o.id {$distinct} NEW.id AND o.is_active AND o.clinic_service_id = NEW.clinic_service_id
            AND o.currency_code = NEW.currency_code
            AND (o.effective_to IS NULL OR NEW.effective_from < o.effective_to)
            AND (NEW.effective_to IS NULL OR o.effective_from < NEW.effective_to))";
        $moved = 'OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id OR OLD.clinic_service_id <> NEW.clinic_service_id';
        $changedTerms = implode(' OR ', array_map(
            fn (string $column): string => "OLD.{$column} <> NEW.{$column}",
            ['currency_code', 'unit_price', 'effective_from', 'is_active'],
        ));
        $rewritesHistory = "OLD.effective_from <= {$today} AND ({$changedTerms} OR NOT OLD.is_active
            OR OLD.effective_to IS NOT NULL OR NEW.effective_to IS NULL OR NEW.effective_to < {$today})";
        $deletesHistory = "OLD.effective_from <= {$today}";

        if ($sqlite) {
            $abort = fn (string $name, string $event, string $when, string $message) => DB::unprepared(
                "CREATE TRIGGER clinic_service_prices_{$name} BEFORE {$event} ON clinic_service_prices WHEN {$when}
                BEGIN SELECT RAISE(ABORT, '{$message}'); END",
            );
            $abort('overlap_insert', 'INSERT', $overlap, 'Price periods overlap.');
            $abort('overlap_update', 'UPDATE', $overlap, 'Price periods overlap.');
            $abort('identity', 'UPDATE', $moved, 'A price cannot move to another service.');
            $abort('history_update', 'UPDATE', $rewritesHistory, 'A started price is history.');
            $abort('history_delete', 'DELETE', $deletesHistory, 'A started price is history.');

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_clinic_service_prices() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF {$deletesHistory} THEN RAISE EXCEPTION 'A started price is history.' USING ERRCODE = '23514'; END IF;
                    RETURN OLD;
                END IF;
                IF TG_OP = 'UPDATE' THEN
                    IF {$moved} THEN RAISE EXCEPTION 'A price cannot move to another service.' USING ERRCODE = '23514'; END IF;
                    IF {$rewritesHistory} THEN RAISE EXCEPTION 'A started price is history.' USING ERRCODE = '23514'; END IF;
                END IF;
                -- Serialize writers of one service so two transactions cannot both pass the overlap check.
                PERFORM pg_advisory_xact_lock(hashtextextended('clinic-service-price:' || NEW.clinic_service_id, 0));
                IF {$overlap} THEN RAISE EXCEPTION 'Price periods overlap.' USING ERRCODE = '23P01'; END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER clinic_service_prices_guard BEFORE INSERT OR UPDATE OR DELETE ON clinic_service_prices
                FOR EACH ROW EXECUTE FUNCTION guard_clinic_service_prices();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_service_prices');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION guard_clinic_service_prices()');
        }
    }
};
