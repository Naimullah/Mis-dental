<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** P04.07: one public name and description per plan and language. A retired plan's rows are frozen. */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';

        DB::statement(<<<'SQL'
            CREATE TABLE subscription_plan_translations (
                plan_id BIGINT NOT NULL REFERENCES subscription_plans (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                locale_code VARCHAR(20) NOT NULL REFERENCES locales (code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                display_name VARCHAR(180) NOT NULL CHECK (length(trim(display_name)) > 0 AND length(display_name) <= 180),
                public_description TEXT NULL CHECK (public_description IS NULL OR (length(trim(public_description)) > 0 AND length(public_description) <= 4000)),
                PRIMARY KEY (plan_id, locale_code)
            )
            SQL);
        DB::statement('CREATE INDEX subscription_plan_translations_locale_idx ON subscription_plan_translations (locale_code)');

        $retired = fn (string $row): string => "EXISTS (SELECT 1 FROM subscription_plans WHERE id = {$row}.plan_id AND status = 'retired')";

        if ($sqlite) {
            $abort = fn (string $name, string $event, string $when, string $message) => DB::unprepared(
                "CREATE TRIGGER subscription_plan_translations_{$name} BEFORE {$event} ON subscription_plan_translations
                WHEN {$when} BEGIN SELECT RAISE(ABORT, '{$message}'); END",
            );
            $abort('insert', 'INSERT', $retired('NEW'), 'Translations of a retired plan are frozen.');
            $abort('update', 'UPDATE', $retired('OLD'), 'Translations of a retired plan are frozen.');
            $abort('delete', 'DELETE', $retired('OLD'), 'Translations of a retired plan are frozen.');
            $abort('identity', 'UPDATE', 'OLD.plan_id <> NEW.plan_id OR OLD.locale_code <> NEW.locale_code', 'A translation cannot move.');

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_subscription_plan_translations() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    PERFORM 1 FROM subscription_plans WHERE id = NEW.plan_id FOR SHARE;
                    IF {$retired('NEW')} THEN RAISE EXCEPTION 'Translations of a retired plan are frozen.' USING ERRCODE = '23514'; END IF;
                    RETURN NEW;
                END IF;
                PERFORM 1 FROM subscription_plans WHERE id = OLD.plan_id FOR SHARE;
                IF {$retired('OLD')} THEN RAISE EXCEPTION 'Translations of a retired plan are frozen.' USING ERRCODE = '23514'; END IF;
                IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
                IF OLD.plan_id <> NEW.plan_id OR OLD.locale_code <> NEW.locale_code THEN
                    RAISE EXCEPTION 'A translation cannot move.' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER subscription_plan_translations_guard BEFORE INSERT OR UPDATE OR DELETE ON subscription_plan_translations
                FOR EACH ROW EXECUTE FUNCTION guard_subscription_plan_translations();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_plan_translations');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION guard_subscription_plan_translations()');
        }
    }
};
