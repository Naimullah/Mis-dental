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
        $checks = $sqlite ? "CHECK (auto_renew IN (0, 1)),
            CHECK (strftime('%Y-%m-%d %H:%M:%S', starts_at) IS starts_at),
            CHECK (strftime('%Y-%m-%d %H:%M:%S', expires_at) IS expires_at),
            CHECK (strftime('%Y-%m-%d %H:%M:%S', grace_until) IS grace_until)," : '';
        DB::statement(<<<SQL
            CREATE TABLE clinic_subscriptions (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                plan_id BIGINT NOT NULL REFERENCES subscription_plans(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                starts_at {$timestamp} NOT NULL,
                expires_at {$timestamp} NOT NULL,
                status VARCHAR(12) NOT NULL DEFAULT 'confirmed' CHECK (status IN ('confirmed', 'cancelled')),
                grace_until {$timestamp} NULL,
                auto_renew BOOLEAN NOT NULL DEFAULT FALSE,
                created_at {$timestamp} NOT NULL DEFAULT CURRENT_TIMESTAMP,
                {$checks}
                CHECK (starts_at < expires_at),
                CHECK (grace_until IS NULL OR grace_until >= expires_at)
            )
            SQL);
        DB::statement('CREATE INDEX clinic_subscriptions_terms_idx ON clinic_subscriptions (clinic_id, starts_at, id)');
        DB::statement('CREATE INDEX clinic_subscriptions_plan_idx ON clinic_subscriptions (plan_id)');

        $immutable = "OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id OR OLD.plan_id <> NEW.plan_id
            OR OLD.starts_at <> NEW.starts_at OR OLD.created_at <> NEW.created_at
            OR OLD.status = 'cancelled' OR NEW.expires_at > OLD.expires_at";
        if ($sqlite) {
            $overlap = "NEW.status = 'confirmed' AND EXISTS (
                SELECT 1 FROM clinic_subscriptions s WHERE s.clinic_id = NEW.clinic_id AND s.status = 'confirmed'
                AND s.starts_at < NEW.expires_at AND s.expires_at > NEW.starts_at";
            $newPlan = "(SELECT status FROM subscription_plans WHERE id = NEW.plan_id) <> 'active'";
            foreach ([
                'insert' => "NEW.status <> 'confirmed' OR {$newPlan} OR ({$overlap}))",
                'update' => "{$immutable} OR ({$overlap} AND s.id <> OLD.id))",
                'delete' => '1',
            ] as $event => $when) {
                DB::unprepared("CREATE TRIGGER clinic_subscriptions_guard_{$event} BEFORE {$event} ON clinic_subscriptions
                    WHEN {$when} BEGIN SELECT RAISE(ABORT, 'Invalid clinic subscription change'); END");
            }

            return;
        }

        DB::statement("ALTER TABLE clinic_subscriptions ADD CONSTRAINT clinic_subscriptions_no_overlap
            EXCLUDE USING gist (numrange(clinic_id, clinic_id, '[]') WITH &&, tstzrange(starts_at, expires_at, '[)') WITH &&)
            WHERE (status = 'confirmed')");
        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_clinic_subscriptions() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE plan_status VARCHAR(12);
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Clinic subscriptions retain their history' USING ERRCODE = '23514';
                ELSIF TG_OP = 'INSERT' THEN
                    SELECT status INTO plan_status FROM subscription_plans WHERE id = NEW.plan_id FOR UPDATE;
                    IF NEW.status <> 'confirmed' OR plan_status <> 'active' THEN
                        RAISE EXCEPTION 'A new subscription requires an active plan' USING ERRCODE = '23514';
                    END IF;
                ELSIF {$immutable} THEN
                    RAISE EXCEPTION 'Invalid clinic subscription change' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER clinic_subscriptions_guard BEFORE INSERT OR UPDATE OR DELETE ON clinic_subscriptions
                FOR EACH ROW EXECUTE FUNCTION guard_clinic_subscriptions();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_subscriptions');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION guard_clinic_subscriptions()');
        }
    }
};
