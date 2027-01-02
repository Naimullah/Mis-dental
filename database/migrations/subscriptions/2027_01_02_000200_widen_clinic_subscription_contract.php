<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->rebuildSqlite();

            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            $this->rebuildPostgres();

            return;
        }

        throw ValidationException::withMessages([
            'database' => ['Table 200 supports in-memory SQLite and PostgreSQL only.'],
        ]);
    }

    public function down(): void
    {
        throw ValidationException::withMessages([
            'clinic_subscriptions' => ['Rollback of table 200 is blocked; retain history and status history.'],
        ]);
    }

    private function rebuildSqlite(): void
    {
        $invalid = DB::table('clinic_subscriptions')
            ->whereNotIn('status', ['confirmed', 'cancelled'])
            ->exists();
        if ($invalid) {
            throw ValidationException::withMessages([
                'clinic_subscriptions' => ['Unexpected status values exist; the migration stopped.'],
            ]);
        }

        DB::statement('PRAGMA foreign_keys=OFF');

        foreach ([
            'subscription_events_no_update',
            'subscription_events_no_delete',
            'subscription_events_no_replace',
            'clinic_subscriptions_guard_insert',
            'clinic_subscriptions_guard_update',
            'clinic_subscriptions_guard_delete',
        ] as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }

        Schema::dropIfExists('clinic_subscriptions_200_new');
        DB::statement(<<<'SQL'
            CREATE TABLE clinic_subscriptions_200_new (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                plan_id BIGINT NOT NULL REFERENCES subscription_plans(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                starts_at DATETIME NOT NULL,
                expires_at DATETIME NOT NULL,
                status VARCHAR(40) NOT NULL DEFAULT 'active'
                    CHECK (status IN ('trial', 'active', 'grace', 'read_only', 'cancelled', 'expired')),
                grace_until DATETIME NULL,
                auto_renew BOOLEAN NOT NULL DEFAULT FALSE
                    CHECK (auto_renew IN (0, 1)),
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CHECK (strftime('%Y-%m-%d %H:%M:%S', starts_at) IS starts_at),
                CHECK (strftime('%Y-%m-%d %H:%M:%S', expires_at) IS expires_at),
                CHECK (grace_until IS NULL OR strftime('%Y-%m-%d %H:%M:%S', grace_until) IS grace_until),
                CHECK (starts_at < expires_at),
                CHECK (grace_until IS NULL OR grace_until >= expires_at)
            )
            SQL);
        DB::statement(<<<'SQL'
            INSERT INTO clinic_subscriptions_200_new
                (id, clinic_id, plan_id, starts_at, expires_at, status, grace_until, auto_renew, created_at)
            SELECT id, clinic_id, plan_id, starts_at, expires_at,
                CASE WHEN status = 'cancelled' THEN 'cancelled' ELSE 'active' END,
                grace_until, auto_renew, created_at
            FROM clinic_subscriptions
            SQL);

        Schema::drop('clinic_subscriptions');
        Schema::rename('clinic_subscriptions_200_new', 'clinic_subscriptions');
        DB::statement('CREATE INDEX clinic_subscriptions_terms_idx ON clinic_subscriptions (clinic_id, starts_at, id)');
        DB::statement('CREATE INDEX clinic_subscriptions_plan_idx ON clinic_subscriptions (plan_id)');

        $live = "('trial', 'active', 'grace', 'read_only')";
        $overlap = "NEW.status IN {$live} AND EXISTS (
            SELECT 1 FROM clinic_subscriptions s WHERE s.clinic_id = NEW.clinic_id AND s.status IN {$live}
            AND s.starts_at < NEW.expires_at AND s.expires_at > NEW.starts_at";
        DB::unprepared("CREATE TRIGGER clinic_subscriptions_guard_insert BEFORE INSERT ON clinic_subscriptions
            WHEN NEW.status NOT IN ('trial', 'active', 'grace', 'read_only', 'cancelled', 'expired')
                OR (SELECT status FROM subscription_plans WHERE id = NEW.plan_id) <> 'active'
                OR ({$overlap}))
            BEGIN SELECT RAISE(ABORT, 'Invalid clinic subscription change'); END");
        DB::unprepared("CREATE TRIGGER clinic_subscriptions_guard_update BEFORE UPDATE ON clinic_subscriptions
            WHEN OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id OR OLD.plan_id <> NEW.plan_id
                OR OLD.starts_at <> NEW.starts_at OR OLD.created_at <> NEW.created_at
                OR OLD.status = 'cancelled' OR NEW.expires_at > OLD.expires_at
                OR ({$overlap} AND s.id <> OLD.id))
            BEGIN SELECT RAISE(ABORT, 'Invalid clinic subscription change'); END");
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER clinic_subscriptions_guard_delete BEFORE DELETE ON clinic_subscriptions
            BEGIN SELECT RAISE(ABORT, 'Clinic subscriptions retain their history'); END
            SQL);

        $this->rebuildSubscriptionEventsSqlite();
        DB::statement('PRAGMA foreign_keys=ON');
    }

    private function rebuildSubscriptionEventsSqlite(): void
    {
        Schema::dropIfExists('subscription_events_200_new');
        DB::statement(<<<'SQL'
            CREATE TABLE subscription_events_200_new (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_subscription_id BIGINT NOT NULL REFERENCES clinic_subscriptions(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                event_type VARCHAR(20) NOT NULL CHECK (event_type IN ('assigned', 'transitioned', 'cancelled', 'renewal_changed')),
                old_status VARCHAR(40) NULL
                    CHECK (old_status IS NULL OR old_status IN ('confirmed', 'trial', 'active', 'grace', 'read_only', 'cancelled', 'expired')),
                new_status VARCHAR(40) NOT NULL
                    CHECK (new_status IN ('confirmed', 'trial', 'active', 'grace', 'read_only', 'cancelled', 'expired')),
                actor_user_id BIGINT NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                reason VARCHAR(500) NULL CHECK (reason IS NULL OR (length(trim(reason)) > 0 AND length(reason) <= 500)),
                occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CHECK ((event_type = 'assigned') = (old_status IS NULL)),
                CHECK ((event_type = 'cancelled') = (new_status = 'cancelled')),
                CHECK (event_type NOT IN ('cancelled', 'transitioned') OR reason IS NOT NULL)
            )
            SQL);
        DB::statement(<<<'SQL'
            INSERT INTO subscription_events_200_new
                (id, clinic_subscription_id, event_type, old_status, new_status, actor_user_id, reason, occurred_at)
            SELECT id, clinic_subscription_id, event_type, old_status, new_status, actor_user_id, reason, occurred_at
            FROM subscription_events
            SQL);
        Schema::drop('subscription_events');
        Schema::rename('subscription_events_200_new', 'subscription_events');
        DB::statement('CREATE INDEX subscription_events_term_idx ON subscription_events (clinic_subscription_id, occurred_at, id)');
        DB::statement('CREATE INDEX subscription_events_actor_idx ON subscription_events (actor_user_id)');
        foreach (['update', 'delete'] as $name) {
            DB::unprepared("CREATE TRIGGER subscription_events_no_{$name} BEFORE ".strtoupper($name)." ON subscription_events
                BEGIN SELECT RAISE(ABORT, 'Subscription events are append-only'); END");
        }
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER subscription_events_no_replace BEFORE INSERT ON subscription_events
            WHEN EXISTS (SELECT 1 FROM subscription_events WHERE id = NEW.id)
            BEGIN SELECT RAISE(ABORT, 'Subscription events are append-only'); END
            SQL);
    }

    private function rebuildPostgres(): void
    {
        $invalid = DB::table('clinic_subscriptions')->whereNotIn('status', ['confirmed', 'cancelled'])->exists();
        if ($invalid) {
            throw ValidationException::withMessages([
                'clinic_subscriptions' => ['Unexpected status values exist; PostgreSQL migration stopped.'],
            ]);
        }

        $all = "('trial', 'active', 'grace', 'read_only', 'cancelled', 'expired')";
        DB::statement('ALTER TABLE clinic_subscriptions DROP CONSTRAINT IF EXISTS clinic_subscriptions_no_overlap');
        DB::statement('ALTER TABLE clinic_subscriptions DROP CONSTRAINT IF EXISTS clinic_subscriptions_status_check');
        DB::statement('ALTER TABLE clinic_subscriptions ALTER COLUMN status TYPE VARCHAR(40)');
        DB::statement("ALTER TABLE clinic_subscriptions ALTER COLUMN status SET DEFAULT 'active'");
        DB::statement("UPDATE clinic_subscriptions SET status = 'active' WHERE status = 'confirmed'");
        DB::statement("ALTER TABLE clinic_subscriptions ADD CONSTRAINT clinic_subscriptions_status_check CHECK (status IN {$all})");
        DB::statement("ALTER TABLE clinic_subscriptions ADD CONSTRAINT clinic_subscriptions_no_overlap
            EXCLUDE USING gist (numrange(clinic_id, clinic_id, '[]') WITH &&, tstzrange(starts_at, expires_at, '[)') WITH &&)
            WHERE (status IN ('trial', 'active', 'grace', 'read_only'))");
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION guard_clinic_subscriptions() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE plan_status TEXT;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Clinic subscriptions retain their history' USING ERRCODE = '23514';
                ELSIF TG_OP = 'INSERT' THEN
                    SELECT status INTO plan_status FROM subscription_plans WHERE id = NEW.plan_id FOR UPDATE;
                    IF NEW.status NOT IN {$all} OR plan_status <> 'active' THEN
                        RAISE EXCEPTION 'A new subscription requires an active plan' USING ERRCODE = '23514';
                    END IF;
                ELSIF OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id OR OLD.plan_id <> NEW.plan_id
                    OR OLD.starts_at <> NEW.starts_at OR OLD.created_at <> NEW.created_at
                    OR OLD.status = 'cancelled' OR NEW.expires_at > OLD.expires_at THEN
                    RAISE EXCEPTION 'Invalid clinic subscription change' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            SQL);

        // History rows are never rewritten, so 'confirmed' stays a valid recorded value.
        foreach (['old_status', 'new_status'] as $column) {
            DB::statement("ALTER TABLE subscription_events DROP CONSTRAINT IF EXISTS subscription_events_{$column}_check");
            DB::statement("ALTER TABLE subscription_events ALTER COLUMN {$column} TYPE VARCHAR(40)");
            DB::statement("ALTER TABLE subscription_events ADD CONSTRAINT subscription_events_{$column}_check
                CHECK ({$column} IN ('confirmed', 'trial', 'active', 'grace', 'read_only', 'cancelled', 'expired'))");
        }
    }
};
