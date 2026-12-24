<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P04.02: prices per plan, country, currency and billing period for [effective_from, effective_to).
 * A price that has started is history: it may only receive an end date, once. Dates are UTC.
 * The amount cap keeps every value exact in SQLite, which stores it as a floating point number.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        $formats = $sqlite ? <<<'SQL'
            CHECK (date(effective_from, '+0 days') IS effective_from),
            CHECK (effective_to IS NULL OR date(effective_to, '+0 days') IS effective_to),
            CHECK (typeof(amount) IN ('integer', 'real')),
            SQL : '';

        DB::statement(<<<SQL
            CREATE TABLE subscription_plan_prices (
                id {$id},
                plan_id BIGINT NOT NULL REFERENCES subscription_plans (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                country_code CHAR(2) NOT NULL REFERENCES countries (iso2) ON UPDATE RESTRICT ON DELETE RESTRICT,
                currency_code CHAR(3) NOT NULL REFERENCES currencies (code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                billing_period_months SMALLINT NOT NULL CHECK (billing_period_months IN (1, 3, 6, 12)),
                amount NUMERIC(19,4) NOT NULL CHECK (amount >= 0 AND amount <= 99999999999.9999),
                effective_from DATE NOT NULL,
                effective_to DATE NULL,
                {$formats}
                CHECK (effective_to IS NULL OR effective_to > effective_from)
            )
            SQL);
        DB::statement('CREATE INDEX subscription_plan_prices_lookup_idx ON subscription_plan_prices (plan_id, country_code, currency_code, billing_period_months, effective_from)');
        DB::statement('CREATE INDEX subscription_plan_prices_country_idx ON subscription_plan_prices (country_code)');
        DB::statement('CREATE INDEX subscription_plan_prices_currency_idx ON subscription_plan_prices (currency_code)');

        $today = $sqlite ? "date('now')" : "(now() AT TIME ZONE 'UTC')::date";
        $distinct = $sqlite ? 'IS NOT' : 'IS DISTINCT FROM';
        $overlap = "EXISTS (SELECT 1 FROM subscription_plan_prices AS o
            WHERE o.id {$distinct} NEW.id AND o.plan_id = NEW.plan_id AND o.country_code = NEW.country_code
            AND o.currency_code = NEW.currency_code AND o.billing_period_months = NEW.billing_period_months
            AND (o.effective_to IS NULL OR NEW.effective_from < o.effective_to)
            AND (NEW.effective_to IS NULL OR o.effective_from < NEW.effective_to))";
        $moved = 'OLD.id <> NEW.id OR OLD.plan_id <> NEW.plan_id';
        $changedTerms = implode(' OR ', array_map(
            fn (string $column): string => "OLD.{$column} <> NEW.{$column}",
            ['country_code', 'currency_code', 'billing_period_months', 'amount', 'effective_from'],
        ));
        // A started price accepts nothing but its first end date, which cannot lie in the past.
        $rewritesHistory = "OLD.effective_from <= {$today} AND ({$changedTerms} OR OLD.effective_to IS NOT NULL
            OR NEW.effective_to IS NULL OR NEW.effective_to < {$today})";
        $deletesHistory = "OLD.effective_from <= {$today}";

        if ($sqlite) {
            $abort = fn (string $name, string $event, string $when, string $message) => DB::unprepared(
                "CREATE TRIGGER subscription_plan_prices_{$name} BEFORE {$event} ON subscription_plan_prices WHEN {$when}
                BEGIN SELECT RAISE(ABORT, '{$message}'); END",
            );
            $abort('overlap_insert', 'INSERT', $overlap, 'Price periods overlap.');
            $abort('overlap_update', 'UPDATE', $overlap, 'Price periods overlap.');
            $abort('identity', 'UPDATE', $moved, 'A price cannot move to another plan.');
            $abort('history_update', 'UPDATE', $rewritesHistory, 'A started price is history.');
            $abort('history_delete', 'DELETE', $deletesHistory, 'A started price is history.');

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_subscription_plan_prices() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF {$deletesHistory} THEN RAISE EXCEPTION 'A started price is history.' USING ERRCODE = '23514'; END IF;
                    RETURN OLD;
                END IF;
                IF TG_OP = 'UPDATE' THEN
                    IF {$moved} THEN RAISE EXCEPTION 'A price cannot move to another plan.' USING ERRCODE = '23514'; END IF;
                    IF {$rewritesHistory} THEN RAISE EXCEPTION 'A started price is history.' USING ERRCODE = '23514'; END IF;
                END IF;
                -- Serialize writers of one plan so two transactions cannot both pass the overlap check.
                PERFORM pg_advisory_xact_lock(hashtextextended('plan-price:' || NEW.plan_id, 0));
                IF {$overlap} THEN RAISE EXCEPTION 'Price periods overlap.' USING ERRCODE = '23P01'; END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER subscription_plan_prices_guard BEFORE INSERT OR UPDATE OR DELETE ON subscription_plan_prices
                FOR EACH ROW EXECUTE FUNCTION guard_subscription_plan_prices();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_plan_prices');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION guard_subscription_plan_prices()');
        }
    }
};
