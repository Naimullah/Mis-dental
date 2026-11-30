<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * user_roles holds platform assignments only: a platform user and a platform role without a clinic.
 * The service already checks this; the database now does too. Clinic roles live in user_branch_roles.
 */
return new class extends Migration
{
    private const ALLOWED = "EXISTS (SELECT 1 FROM users u, roles r WHERE u.id = NEW.user_id AND r.id = NEW.role_id
        AND u.scope = 'platform' AND r.scope = 'platform' AND r.clinic_id IS NULL)";

    public function up(): void
    {
        $mismatched = DB::table('user_roles')
            ->join('users', 'users.id', '=', 'user_roles.user_id')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where(fn ($query) => $query->where('users.scope', '<>', 'platform')
                ->orWhere('roles.scope', '<>', 'platform')->orWhereNotNull('roles.clinic_id'))
            ->count();
        if ($mismatched > 0) {
            throw new RuntimeException("{$mismatched} user role assignment(s) mix scopes; remove them before migrating.");
        }

        $allowed = self::ALLOWED;
        $assignedUser = 'OLD.scope <> NEW.scope AND EXISTS (SELECT 1 FROM user_roles WHERE user_id = OLD.id)';
        $assignedRole = 'OLD.scope <> NEW.scope AND EXISTS (SELECT 1 FROM user_roles WHERE role_id = OLD.id)';

        if (DB::getDriverName() === 'sqlite') {
            $abort = fn (string $name, string $event, string $table, string $when) => DB::unprepared(
                "CREATE TRIGGER {$name} BEFORE {$event} ON {$table} WHEN {$when}
                BEGIN SELECT RAISE(ABORT, 'User role scopes do not match'); END",
            );
            $abort('user_roles_scope_insert', 'INSERT', 'user_roles', "NOT {$allowed}");
            $abort('user_roles_scope_update', 'UPDATE', 'user_roles', "NOT {$allowed}");
            $abort('users_scope_assigned_guard', 'UPDATE OF scope', 'users', $assignedUser);
            $abort('roles_scope_assigned_guard', 'UPDATE OF scope', 'roles', $assignedRole);

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_user_role_scopes() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_TABLE_NAME = 'user_roles' THEN
                    IF NOT {$allowed} THEN RAISE EXCEPTION 'User role scopes do not match' USING ERRCODE = '23514'; END IF;
                ELSIF TG_TABLE_NAME = 'users' THEN
                    IF {$assignedUser} THEN RAISE EXCEPTION 'User role scopes do not match' USING ERRCODE = '23514'; END IF;
                ELSE
                    IF {$assignedRole} THEN RAISE EXCEPTION 'User role scopes do not match' USING ERRCODE = '23514'; END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER user_roles_scope_guard BEFORE INSERT OR UPDATE ON user_roles
                FOR EACH ROW EXECUTE FUNCTION guard_user_role_scopes();
            CREATE TRIGGER users_scope_assigned_guard BEFORE UPDATE OF scope ON users
                FOR EACH ROW EXECUTE FUNCTION guard_user_role_scopes();
            CREATE TRIGGER roles_scope_assigned_guard BEFORE UPDATE OF scope ON roles
                FOR EACH ROW EXECUTE FUNCTION guard_user_role_scopes();
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            foreach (['user_roles_scope_insert', 'user_roles_scope_update', 'users_scope_assigned_guard', 'roles_scope_assigned_guard'] as $name) {
                DB::statement("DROP TRIGGER {$name}");
            }

            return;
        }

        DB::statement('DROP TRIGGER user_roles_scope_guard ON user_roles');
        DB::statement('DROP TRIGGER users_scope_assigned_guard ON users');
        DB::statement('DROP TRIGGER roles_scope_assigned_guard ON roles');
        DB::statement('DROP FUNCTION guard_user_role_scopes()');
    }
};
