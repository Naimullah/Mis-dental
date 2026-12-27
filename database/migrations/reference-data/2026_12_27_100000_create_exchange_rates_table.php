<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table 145: a platform list of exchange rates. One unit of the base currency is worth
 * `exchange_rate` units of the quote currency. Rows are archived and restored, never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        // SQLite would otherwise keep text in a numeric column and accept an impossible date.
        $checks = $sqlite ? "CHECK (typeof(exchange_rate) IN ('integer','real')),
            CHECK (date(rate_date, '+0 days') IS rate_date)," : '';
        DB::statement(<<<SQL
            CREATE TABLE exchange_rates (
                id {$id},
                base_currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                quote_currency_code CHAR(3) NOT NULL REFERENCES currencies(code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                exchange_rate NUMERIC(20,10) NOT NULL CHECK (exchange_rate > 0 AND exchange_rate < 10000000000),
                rate_date DATE NOT NULL,
                source_name VARCHAR(180) NOT NULL CHECK (length(trim(source_name)) > 0 AND length(source_name) <= 180),
                deleted_at TIMESTAMP NULL,
                {$checks}
                CHECK (base_currency_code <> quote_currency_code)
            )
            SQL);
        DB::statement('CREATE INDEX exchange_rates_pair_idx ON exchange_rates (base_currency_code, quote_currency_code)');
        DB::statement('CREATE UNIQUE INDEX exchange_rates_live_unique ON exchange_rates (base_currency_code, quote_currency_code, rate_date, lower(source_name)) WHERE deleted_at IS NULL');

        // PostgreSQL gets the constraints and indexes above; its delete guard is not written.
        if (! $sqlite) {
            return;
        }
        DB::unprepared("CREATE TRIGGER exchange_rates_retain BEFORE DELETE ON exchange_rates
            BEGIN SELECT RAISE(ABORT, 'exchange_rates_retain'); END");
        // INSERT OR REPLACE would otherwise remove a row without firing the delete guard.
        DB::unprepared("CREATE TRIGGER exchange_rates_replace BEFORE INSERT ON exchange_rates
            WHEN EXISTS (SELECT 1 FROM exchange_rates WHERE id = NEW.id OR (deleted_at IS NULL AND NEW.deleted_at IS NULL
                AND base_currency_code = NEW.base_currency_code AND quote_currency_code = NEW.quote_currency_code
                AND rate_date = NEW.rate_date AND lower(source_name) = lower(NEW.source_name)))
            BEGIN SELECT RAISE(ABORT, 'exchange_rates_replace'); END");
    }

    public function down(): void
    {
        if (Schema::hasTable('exchange_rates') && DB::table('exchange_rates')->exists()) {
            throw new RuntimeException('Cannot drop retained exchange rates.');
        }
        Schema::dropIfExists('exchange_rates');
    }
};
