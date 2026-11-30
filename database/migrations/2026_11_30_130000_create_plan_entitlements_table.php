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
        $enabledCheck = $sqlite ? 'CHECK (enabled IN (0, 1))' : '';
        $limitCheck = $sqlite ? "AND typeof(limit_value) = 'integer'" : '';
        DB::statement(<<<SQL
            CREATE TABLE plan_entitlements (
                id {$id},
                plan_id BIGINT NOT NULL REFERENCES subscription_plans(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                feature_code VARCHAR(64) NOT NULL CHECK (length(trim(feature_code)) BETWEEN 1 AND 64),
                enabled BOOLEAN NOT NULL {$enabledCheck},
                limit_value INTEGER NULL CHECK (limit_value IS NULL OR (enabled AND limit_value BETWEEN 0 AND 2147483647 {$limitCheck})),
                UNIQUE (plan_id, feature_code)
            )
            SQL);

        $immutable = 'OLD.id <> NEW.id OR OLD.plan_id <> NEW.plan_id OR OLD.feature_code <> NEW.feature_code';
        if ($sqlite) {
            foreach (['insert', 'update', 'delete'] as $event) {
                $row = $event === 'delete' ? 'OLD' : 'NEW';
                $when = "(SELECT status FROM subscription_plans WHERE id = {$row}.plan_id) <> 'draft'";
                if ($event === 'update') {
                    $when .= " OR {$immutable}";
                }
                DB::unprepared("CREATE TRIGGER plan_entitlements_guard_{$event} BEFORE {$event} ON plan_entitlements
                    WHEN {$when} BEGIN SELECT RAISE(ABORT, 'Invalid plan entitlement change'); END");
            }

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_plan_entitlements() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE parent_id BIGINT;
            DECLARE parent_status VARCHAR(12);
            BEGIN
                IF TG_OP = 'UPDATE' AND ({$immutable}) THEN
                    RAISE EXCEPTION 'Plan entitlement identity is immutable' USING ERRCODE = '23514';
                END IF;
                IF TG_OP = 'DELETE' THEN
                    parent_id := OLD.plan_id;
                ELSE
                    parent_id := NEW.plan_id;
                END IF;
                SELECT status INTO parent_status FROM subscription_plans WHERE id = parent_id FOR UPDATE;
                IF parent_status <> 'draft' THEN
                    RAISE EXCEPTION 'Only draft plan entitlements can change' USING ERRCODE = '23514';
                END IF;
                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER plan_entitlements_guard BEFORE INSERT OR UPDATE OR DELETE ON plan_entitlements
                FOR EACH ROW EXECUTE FUNCTION guard_plan_entitlements();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_entitlements');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION guard_plan_entitlements()');
        }
    }
};
