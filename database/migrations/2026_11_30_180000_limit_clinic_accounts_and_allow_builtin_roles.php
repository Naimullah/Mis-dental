<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One account belongs to one clinic, and branch memberships may now hold the shared built-in
 * clinic roles as well as the clinic's own roles.
 */
return new class extends Migration
{
    private const MESSAGE = 'Only roles of this clinic can be assigned.';

    public function up(): void
    {
        if (DB::table('user_branch_memberships')->select('user_id')->groupBy('user_id')->havingRaw('COUNT(DISTINCT clinic_id) > 1')->exists()) {
            throw new RuntimeException('Resolve users with memberships in more than one clinic before migrating.');
        }

        $this->replaceRoleRule($this->wrongRole(allowBuiltIn: true));

        $otherClinic = 'EXISTS (SELECT 1 FROM user_branch_memberships WHERE user_id = NEW.user_id AND clinic_id <> NEW.clinic_id)';
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER user_branch_memberships_one_clinic BEFORE INSERT ON user_branch_memberships
                WHEN {$otherClinic} BEGIN SELECT RAISE(ABORT, 'A user belongs to one clinic.'); END");

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_membership_one_clinic() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                -- Serialize one user's inserts so two clinics cannot both pass the check.
                PERFORM pg_advisory_xact_lock(hashtextextended('membership-clinic:' || NEW.user_id, 0));
                IF {$otherClinic} THEN RAISE EXCEPTION 'A user belongs to one clinic.' USING ERRCODE = '23514'; END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER user_branch_memberships_one_clinic BEFORE INSERT ON user_branch_memberships
                FOR EACH ROW EXECUTE FUNCTION guard_membership_one_clinic();
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER user_branch_memberships_one_clinic');
        } else {
            DB::statement('DROP TRIGGER user_branch_memberships_one_clinic ON user_branch_memberships');
            DB::statement('DROP FUNCTION guard_membership_one_clinic()');
        }
        $this->replaceRoleRule($this->wrongRole(allowBuiltIn: false));
    }

    private function wrongRole(bool $allowBuiltIn): string
    {
        $own = 'NOT r.is_system AND r.clinic_id = m.clinic_id';
        $allowed = $allowBuiltIn ? "((r.is_system AND r.clinic_id IS NULL) OR ({$own}))" : $own;

        return "NOT EXISTS (SELECT 1 FROM roles r JOIN user_branch_memberships m ON m.id = NEW.membership_id
            WHERE r.id = NEW.role_id AND r.scope = 'clinic' AND {$allowed})";
    }

    private function replaceRoleRule(string $wrongRole): void
    {
        $message = self::MESSAGE;
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER user_branch_roles_scope');
            DB::unprepared("CREATE TRIGGER user_branch_roles_scope BEFORE INSERT ON user_branch_roles
                WHEN {$wrongRole} BEGIN SELECT RAISE(ABORT, '{$message}'); END");

            return;
        }

        $revoked = fn (string $row): string => "EXISTS (SELECT 1 FROM user_branch_memberships WHERE id = {$row}.membership_id AND status = 'revoked')";
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION guard_user_branch_role() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' THEN RAISE EXCEPTION 'Role assignments are added or removed, never edited.'; END IF;
                IF TG_OP = 'DELETE' THEN
                    PERFORM 1 FROM user_branch_memberships WHERE id = OLD.membership_id FOR SHARE;
                    IF {$revoked('OLD')} THEN RAISE EXCEPTION 'Roles of a revoked membership cannot change.'; END IF;
                    RETURN OLD;
                END IF;
                PERFORM 1 FROM user_branch_memberships WHERE id = NEW.membership_id FOR SHARE;
                PERFORM 1 FROM roles WHERE id = NEW.role_id FOR SHARE;
                IF {$revoked('NEW')} THEN RAISE EXCEPTION 'Roles of a revoked membership cannot change.'; END IF;
                IF {$wrongRole} THEN RAISE EXCEPTION '{$message}'; END IF;
                RETURN NEW;
            END;
            $$;
            SQL);
    }
};
