<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        DB::transaction(function (): void {
            $inconsistent = DB::table('users')
                ->where('scope', '<>', 'clinic')
                ->whereRaw(<<<'SQL'
                    (
                        EXISTS (SELECT 1 FROM employees WHERE employees.user_id = users.id)
                        OR EXISTS (
                            SELECT 1 FROM user_branch_memberships
                            WHERE user_branch_memberships.user_id = users.id
                        )
                    )
                    SQL)
                ->exists();

            if ($inconsistent) {
                throw new RuntimeException(
                    'Existing employee or branch membership records reference a non-clinic user.'
                );
            }

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER users_linked_clinic_scope_guard
                BEFORE UPDATE OF scope ON users
                FOR EACH ROW
                WHEN OLD.scope = 'clinic'
                    AND NEW.scope = 'platform'
                    AND (
                        EXISTS (SELECT 1 FROM employees WHERE employees.user_id = OLD.id)
                        OR EXISTS (
                            SELECT 1 FROM user_branch_memberships
                            WHERE user_branch_memberships.user_id = OLD.id
                        )
                    )
                BEGIN
                    SELECT RAISE(ABORT, 'Clinic user scope is protected by existing relationships.');
                END
                SQL);
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS users_linked_clinic_scope_guard');
        }
    }
};
