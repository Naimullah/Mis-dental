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

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER audit_log_changes_no_replace
            BEFORE INSERT ON audit_log_changes
            FOR EACH ROW
            WHEN EXISTS (
                SELECT 1 FROM audit_log_changes
                WHERE audit_log_id = NEW.audit_log_id AND field = NEW.field
            )
            BEGIN
                SELECT RAISE(ABORT, 'Audit changes are append-only');
            END
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS audit_log_changes_no_replace');
        }
    }
};
