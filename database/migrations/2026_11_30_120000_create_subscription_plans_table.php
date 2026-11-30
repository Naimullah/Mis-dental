<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        $timestamp = $sqlite ? 'DATETIME' : 'TIMESTAMPTZ';
        $code = $sqlite ? "code GLOB '[A-Z0-9]*' AND code NOT GLOB '*[^A-Z0-9-]*'" : "code ~ '^[A-Z0-9][A-Z0-9-]*$'";
        DB::statement(<<<SQL
            CREATE TABLE subscription_plans (
                id {$id},
                code VARCHAR(32) NOT NULL UNIQUE CHECK (length(code) BETWEEN 1 AND 32 AND {$code}),
                name VARCHAR(160) NOT NULL CHECK (length(trim(name)) BETWEEN 1 AND 160),
                status VARCHAR(12) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'active', 'retired')),
                created_at {$timestamp} NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);
        DB::statement('CREATE INDEX subscription_plans_status_id_idx ON subscription_plans (status, id)');
        $invalid = "OLD.id <> NEW.id OR OLD.code <> NEW.code OR OLD.created_at <> NEW.created_at
            OR (OLD.status = 'retired' AND (NEW.status <> 'retired' OR NEW.name <> OLD.name))
            OR (OLD.status = 'active' AND NEW.status = 'draft')";
        if ($sqlite) {
            foreach ([
                'insert' => "NEW.status <> 'draft'",
                'update' => $invalid,
                'delete' => '1',
            ] as $event => $condition) {
                DB::unprepared("CREATE TRIGGER subscription_plans_guard_{$event} BEFORE {$event} ON subscription_plans
                    WHEN {$condition} BEGIN SELECT RAISE(ABORT, 'Invalid subscription plan lifecycle change'); END");
            }

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_subscription_plans() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Subscription plans cannot be deleted' USING ERRCODE = '23514';
                ELSIF TG_OP = 'INSERT' THEN
                    IF NEW.status <> 'draft' THEN
                        RAISE EXCEPTION 'New subscription plans must be drafts' USING ERRCODE = '23514';
                    END IF;
                ELSIF {$invalid} THEN
                    RAISE EXCEPTION 'Invalid subscription plan lifecycle change' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER subscription_plans_guard BEFORE INSERT OR UPDATE OR DELETE ON subscription_plans
                FOR EACH ROW EXECUTE FUNCTION guard_subscription_plans();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_plans');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION guard_subscription_plans()');
        }
    }
};
