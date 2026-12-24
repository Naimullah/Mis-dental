<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * T04.02: clinic roles held through one branch membership. Only the clinic's own custom roles
 * fit, a revoked membership's rows are frozen history, and an assigned role cannot move.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $timestamp = $sqlite ? 'DATETIME' : 'TIMESTAMPTZ';
        DB::statement(<<<SQL
            CREATE TABLE user_branch_roles (
                membership_id BIGINT NOT NULL REFERENCES user_branch_memberships (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                role_id BIGINT NOT NULL REFERENCES roles (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                assigned_by BIGINT NOT NULL REFERENCES users (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                assigned_at {$timestamp} NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (membership_id, role_id)
            )
            SQL);
        DB::statement('CREATE INDEX user_branch_roles_role_idx ON user_branch_roles (role_id)');
        DB::statement('CREATE INDEX user_branch_roles_assigner_idx ON user_branch_roles (assigned_by)');

        $wrongRole = "NOT EXISTS (SELECT 1 FROM roles r JOIN user_branch_memberships m ON m.id = NEW.membership_id
            WHERE r.id = NEW.role_id AND r.scope = 'clinic' AND NOT r.is_system AND r.clinic_id = m.clinic_id)";
        $revoked = fn (string $row): string => "EXISTS (SELECT 1 FROM user_branch_memberships WHERE id = {$row}.membership_id AND status = 'revoked')";
        $assigned = 'EXISTS (SELECT 1 FROM user_branch_roles WHERE role_id = OLD.id)';

        if ($sqlite) {
            $abort = fn (string $name, string $event, string $table, string $when, string $message) => DB::unprepared(
                "CREATE TRIGGER {$name} BEFORE {$event} ON {$table} WHEN {$when} BEGIN SELECT RAISE(ABORT, '{$message}'); END",
            );
            $abort('user_branch_roles_scope', 'INSERT', 'user_branch_roles', $wrongRole, 'Only roles of this clinic can be assigned.');
            $abort('user_branch_roles_frozen_insert', 'INSERT', 'user_branch_roles', $revoked('NEW'), 'Roles of a revoked membership cannot change.');
            $abort('user_branch_roles_frozen_delete', 'DELETE', 'user_branch_roles', $revoked('OLD'), 'Roles of a revoked membership cannot change.');
            $abort('user_branch_roles_immutable', 'UPDATE', 'user_branch_roles', '1', 'Role assignments are added or removed, never edited.');
            $abort('roles_assigned_to_branch_guard', 'UPDATE OF scope, clinic_id, is_system', 'roles',
                "(OLD.scope IS NOT NEW.scope OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.is_system IS NOT NEW.is_system) AND {$assigned}",
                'An assigned role cannot change scope or clinic.');

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_user_branch_role() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' THEN RAISE EXCEPTION 'Role assignments are added or removed, never edited.'; END IF;
                IF TG_OP = 'DELETE' THEN
                    PERFORM 1 FROM user_branch_memberships WHERE id = OLD.membership_id FOR SHARE;
                    IF {$revoked('OLD')} THEN RAISE EXCEPTION 'Roles of a revoked membership cannot change.'; END IF;
                    RETURN OLD;
                END IF;
                -- Hold both parents so a revocation or role change cannot slip in between check and insert.
                PERFORM 1 FROM user_branch_memberships WHERE id = NEW.membership_id FOR SHARE;
                PERFORM 1 FROM roles WHERE id = NEW.role_id FOR SHARE;
                IF {$revoked('NEW')} THEN RAISE EXCEPTION 'Roles of a revoked membership cannot change.'; END IF;
                IF {$wrongRole} THEN RAISE EXCEPTION 'Only roles of this clinic can be assigned.'; END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER user_branch_roles_guard BEFORE INSERT OR UPDATE OR DELETE ON user_branch_roles
                FOR EACH ROW EXECUTE FUNCTION guard_user_branch_role();
            CREATE FUNCTION guard_branch_assigned_role() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF (OLD.scope IS DISTINCT FROM NEW.scope OR OLD.clinic_id IS DISTINCT FROM NEW.clinic_id
                    OR OLD.is_system IS DISTINCT FROM NEW.is_system) AND {$assigned}
                THEN RAISE EXCEPTION 'An assigned role cannot change scope or clinic.'; END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER roles_assigned_to_branch_guard BEFORE UPDATE OF scope, clinic_id, is_system ON roles
                FOR EACH ROW EXECUTE FUNCTION guard_branch_assigned_role();
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER roles_assigned_to_branch_guard');
        } else {
            DB::statement('DROP TRIGGER roles_assigned_to_branch_guard ON roles');
        }
        Schema::dropIfExists('user_branch_roles');
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('DROP FUNCTION guard_user_branch_role()');
            DB::statement('DROP FUNCTION guard_branch_assigned_role()');
        }
    }
};
