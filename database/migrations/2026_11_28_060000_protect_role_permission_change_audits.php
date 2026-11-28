<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if ($driver === 'pgsql') {
            DB::unprepared('CREATE TRIGGER rpca_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON role_permission_change_audits FOR EACH STATEMENT EXECUTE FUNCTION reject_audit_log_change()');

            return;
        }

        foreach (['UPDATE', 'DELETE'] as $operation) {
            $name = 'rpca_no_'.strtolower($operation);
            $body = $driver === 'sqlite'
                ? "BEGIN SELECT RAISE(ABORT, 'Role permission audits are append-only'); END"
                : "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Role permission audits are append-only'";
            DB::unprepared("CREATE TRIGGER {$name} BEFORE {$operation} ON role_permission_change_audits FOR EACH ROW {$body}");
        }
        if ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER rpca_no_replace BEFORE INSERT ON role_permission_change_audits
                WHEN EXISTS (SELECT 1 FROM role_permission_change_audits
                    WHERE id = NEW.id OR change_request_id = NEW.change_request_id)
                BEGIN SELECT RAISE(ABORT, 'Role permission audits are append-only'); END
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER rpca_immutable ON role_permission_change_audits');

            return;
        }
        foreach (['rpca_no_update', 'rpca_no_delete', 'rpca_no_replace'] as $name) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
        }
    }
};
