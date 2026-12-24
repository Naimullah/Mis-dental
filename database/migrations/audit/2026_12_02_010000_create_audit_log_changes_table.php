<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Before-and-after values of an audited change, one row per changed field. Append-only like
 * audit_logs, and signed like it. Used by the P02 translation audit; plain text values only.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'pgsql'], true)) {
            throw new RuntimeException('Audit change protection is unavailable for this database driver.');
        }

        DB::statement(<<<'SQL'
            CREATE TABLE audit_log_changes (
                audit_log_id CHAR(26) NOT NULL REFERENCES audit_logs (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                field VARCHAR(40) NOT NULL CHECK (length(field) > 0),
                old_value TEXT NULL,
                new_value TEXT NULL,
                integrity_hash CHAR(64) NOT NULL,
                PRIMARY KEY (audit_log_id, field),
                CHECK (old_value IS NOT NULL OR new_value IS NOT NULL)
            )
            SQL);

        if ($driver === 'pgsql') {
            DB::unprepared('CREATE TRIGGER audit_log_changes_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON audit_log_changes FOR EACH STATEMENT EXECUTE FUNCTION reject_audit_log_change()');

            return;
        }

        foreach (['UPDATE', 'DELETE'] as $operation) {
            DB::unprepared('CREATE TRIGGER audit_log_changes_no_'.strtolower($operation)." BEFORE {$operation} ON audit_log_changes FOR EACH ROW BEGIN SELECT RAISE(ABORT, 'Audit changes are append-only'); END");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_log_changes');
    }
};
