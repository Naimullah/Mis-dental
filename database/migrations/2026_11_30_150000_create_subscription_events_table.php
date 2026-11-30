<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** P04.06: append-only history of what happened to a clinic subscription. Nothing is backfilled. */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        $timestamp = $sqlite ? 'DATETIME' : 'TIMESTAMPTZ';

        DB::statement(<<<SQL
            CREATE TABLE subscription_events (
                id {$id},
                clinic_subscription_id BIGINT NOT NULL REFERENCES clinic_subscriptions (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                event_type VARCHAR(20) NOT NULL CHECK (event_type IN ('assigned', 'transitioned', 'cancelled', 'renewal_changed')),
                old_status VARCHAR(12) NULL CHECK (old_status IN ('confirmed', 'cancelled')),
                new_status VARCHAR(12) NOT NULL CHECK (new_status IN ('confirmed', 'cancelled')),
                actor_user_id BIGINT NOT NULL REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                reason VARCHAR(500) NULL CHECK (reason IS NULL OR (length(trim(reason)) > 0 AND length(reason) <= 500)),
                occurred_at {$timestamp} NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CHECK ((event_type = 'assigned') = (old_status IS NULL)),
                CHECK ((event_type = 'cancelled') = (new_status = 'cancelled')),
                CHECK (event_type NOT IN ('cancelled', 'transitioned') OR reason IS NOT NULL)
            )
            SQL);
        DB::statement('CREATE INDEX subscription_events_term_idx ON subscription_events (clinic_subscription_id, occurred_at, id)');
        DB::statement('CREATE INDEX subscription_events_actor_idx ON subscription_events (actor_user_id)');

        if ($sqlite) {
            foreach (['update' => 'UPDATE', 'delete' => 'DELETE'] as $name => $event) {
                DB::unprepared("CREATE TRIGGER subscription_events_no_{$name} BEFORE {$event} ON subscription_events
                    BEGIN SELECT RAISE(ABORT, 'Subscription events are append-only'); END");
            }
            DB::unprepared("CREATE TRIGGER subscription_events_no_replace BEFORE INSERT ON subscription_events
                WHEN EXISTS (SELECT 1 FROM subscription_events WHERE id = NEW.id)
                BEGIN SELECT RAISE(ABORT, 'Subscription events are append-only'); END");

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION reject_subscription_event_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Subscription events are append-only' USING ERRCODE = '23514';
            END;
            $$;
            CREATE TRIGGER subscription_events_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON subscription_events
                FOR EACH STATEMENT EXECUTE FUNCTION reject_subscription_event_change();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_events');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION reject_subscription_event_change()');
        }
    }
};
