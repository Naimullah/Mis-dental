<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * T04.01: which clinic users may work at which branch, and when. Rows are history:
 * never deleted, owner and start never change, and a revoked row never changes again.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        $timestamp = $sqlite ? 'DATETIME' : 'TIMESTAMPTZ';
        $formats = $sqlite ? <<<'SQL'
            CHECK (is_primary IN (0, 1)),
            CHECK (strftime('%Y-%m-%d %H:%M:%S', starts_at, '+0 seconds') IS starts_at),
            CHECK (ends_at IS NULL OR strftime('%Y-%m-%d %H:%M:%S', ends_at, '+0 seconds') IS ends_at),
            SQL : '';

        DB::statement(<<<SQL
            CREATE TABLE user_branch_memberships (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                user_id BIGINT NOT NULL REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id BIGINT NOT NULL,
                starts_at {$timestamp} NOT NULL,
                ends_at {$timestamp} NULL,
                status VARCHAR(20) NOT NULL CHECK (status IN ('active', 'suspended', 'revoked')),
                is_primary BOOLEAN NOT NULL DEFAULT FALSE,
                created_at {$timestamp} NOT NULL DEFAULT CURRENT_TIMESTAMP,
                {$formats}
                CHECK (ends_at IS NULL OR ends_at > starts_at),
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement("CREATE UNIQUE INDEX user_branch_memberships_one_primary ON user_branch_memberships (clinic_id, user_id) WHERE is_primary AND status <> 'revoked'");
        DB::statement('CREATE INDEX user_branch_memberships_branch_idx ON user_branch_memberships (clinic_id, branch_id, starts_at)');
        DB::statement('CREATE INDEX user_branch_memberships_user_idx ON user_branch_memberships (user_id, branch_id)');

        $notClinicUser = "NOT EXISTS (SELECT 1 FROM users WHERE id = NEW.user_id AND scope = 'clinic')";
        $overlap = "NEW.status <> 'revoked' AND EXISTS (SELECT 1 FROM user_branch_memberships AS o
            WHERE o.user_id = NEW.user_id AND o.branch_id = NEW.branch_id AND o.status <> 'revoked' AND o.id IS DISTINCT FROM NEW.id
            AND (o.ends_at IS NULL OR NEW.starts_at < o.ends_at) AND (NEW.ends_at IS NULL OR o.starts_at < NEW.ends_at))";
        $changed = implode(' OR ', array_map(
            fn (string $column): string => "OLD.{$column} IS DISTINCT FROM NEW.{$column}",
            ['id', 'clinic_id', 'user_id', 'branch_id', 'starts_at', 'created_at'],
        ));

        if ($sqlite) {
            // SQLite spells IS DISTINCT FROM as IS NOT. A new row has no id yet (-1) inside BEFORE INSERT.
            [$overlap, $changed] = str_replace('IS DISTINCT FROM', 'IS NOT', [$overlap, $changed]);
            $abort = fn (string $name, string $event, string $when, string $message) => DB::unprepared(
                "CREATE TRIGGER user_branch_memberships_{$name} BEFORE {$event} ON user_branch_memberships WHEN {$when}
                BEGIN SELECT RAISE(ABORT, '{$message}'); END",
            );
            $abort('scope', 'INSERT', $notClinicUser, 'Only clinic users can be branch members.');
            $abort('overlap_insert', 'INSERT', $overlap, 'Branch membership overlaps.');
            $abort('overlap_update', 'UPDATE', $overlap, 'Branch membership overlaps.');
            $abort('identity', 'UPDATE', $changed, 'Branch membership identity is immutable.');
            $abort('revoked', 'UPDATE', "OLD.status = 'revoked'", 'A revoked branch membership cannot change.');
            $abort('delete', 'DELETE', '1', 'Branch memberships are retained.');

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_user_branch_membership() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Branch memberships are retained.'; END IF;
                IF TG_OP = 'INSERT' THEN
                    IF {$notClinicUser} THEN RAISE EXCEPTION 'Only clinic users can be branch members.'; END IF;
                ELSE
                    IF OLD.status = 'revoked' THEN RAISE EXCEPTION 'A revoked branch membership cannot change.'; END IF;
                    IF {$changed} THEN RAISE EXCEPTION 'Branch membership identity is immutable.'; END IF;
                END IF;
                -- Serialize writers of one user and branch so two transactions cannot both pass the check.
                PERFORM pg_advisory_xact_lock(hashtextextended('branch-membership:' || NEW.user_id || ':' || NEW.branch_id, 0));
                IF {$overlap} THEN RAISE EXCEPTION 'Branch membership overlaps.'; END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER user_branch_memberships_guard BEFORE INSERT OR UPDATE OR DELETE ON user_branch_memberships
                FOR EACH ROW EXECUTE FUNCTION guard_user_branch_membership();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('user_branch_memberships');

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('DROP FUNCTION guard_user_branch_membership()');
        }
    }
};
