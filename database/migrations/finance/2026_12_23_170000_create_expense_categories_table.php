<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table 115: one clinic's expense categories. A code is unique in its clinic; clinic and code never change; a
 * category is deactivated, never deleted. (clinic_id, id) is unique so later finance tables can use composite keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        $code = $sqlite
            ? "length(code) BETWEEN 2 AND 40 AND substr(code, 1, 1) GLOB '[A-Z]' AND code NOT GLOB '*[^A-Z0-9_]*'"
            : "code ~ '^[A-Z][A-Z0-9_]{1,39}$'";

        DB::statement(<<<SQL
            CREATE TABLE expense_categories (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                code VARCHAR(40) NOT NULL CHECK ({$code}),
                name VARCHAR(180) NOT NULL CHECK (length(trim(name)) > 0 AND length(name) <= 180),
                is_active BOOLEAN NOT NULL DEFAULT TRUE CHECK (is_active IN (FALSE, TRUE)),
                UNIQUE (clinic_id, id)
            )
            SQL);
        // Codes can only be uppercase, so this is also unique ignoring case.
        DB::statement('CREATE UNIQUE INDEX expense_categories_clinic_code_unique ON expense_categories (clinic_id, code)');

        if ($sqlite) {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER expense_categories_identity BEFORE UPDATE ON expense_categories
                WHEN NEW.id IS NOT OLD.id OR NEW.clinic_id IS NOT OLD.clinic_id OR NEW.code IS NOT OLD.code
                BEGIN
                    SELECT RAISE(ABORT, 'An expense category keeps its clinic and code');
                END
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER expense_categories_no_delete BEFORE DELETE ON expense_categories
                BEGIN
                    SELECT RAISE(ABORT, 'Expense categories are deactivated, not deleted');
                END
                SQL);

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION guard_expense_categories() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Expense categories are deactivated, not deleted' USING ERRCODE = '23514';
                END IF;
                IF NEW.id IS DISTINCT FROM OLD.id OR NEW.clinic_id IS DISTINCT FROM OLD.clinic_id OR NEW.code IS DISTINCT FROM OLD.code THEN
                    RAISE EXCEPTION 'An expense category keeps its clinic and code' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER expense_categories_guard BEFORE UPDATE OR DELETE ON expense_categories
                FOR EACH ROW EXECUTE FUNCTION guard_expense_categories();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_categories');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS guard_expense_categories()');
        }
    }
};
