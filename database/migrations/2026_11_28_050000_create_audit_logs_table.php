<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'pgsql', 'mysql', 'mariadb'], true)) {
            throw new RuntimeException('Audit log protection is unavailable for this database driver.');
        }

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->dateTime('occurred_at');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('action', 80);
            $table->string('entity_type', 40);
            $table->string('entity_id', 80)->nullable();
            $table->unsignedBigInteger('clinic_id')->nullable();
            $table->string('result', 10);
            $table->string('source', 10);
            $table->string('scope', 10);
            $table->char('integrity_hash', 64);
            $table->index(['scope', 'occurred_at', 'id']);
            $table->index(['scope', 'clinic_id', 'occurred_at']);
            $table->index(['scope', 'action', 'occurred_at']);
            $table->index(['scope', 'actor_id', 'occurred_at']);
        });

        if ($driver === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE FUNCTION reject_audit_log_change() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    RAISE EXCEPTION 'Audit logs are append-only';
                END;
                $$;
                CREATE TRIGGER audit_logs_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON audit_logs
                    FOR EACH STATEMENT EXECUTE FUNCTION reject_audit_log_change();
                SQL);

            return;
        }

        foreach (['UPDATE', 'DELETE'] as $operation) {
            $name = 'audit_logs_no_'.strtolower($operation);
            $body = $driver === 'sqlite'
                ? "BEGIN SELECT RAISE(ABORT, 'Audit logs are append-only'); END"
                : "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Audit logs are append-only'";
            DB::unprepared("CREATE TRIGGER {$name} BEFORE {$operation} ON audit_logs FOR EACH ROW {$body}");
        }

        if ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER audit_logs_no_replace BEFORE INSERT ON audit_logs
                WHEN EXISTS (SELECT 1 FROM audit_logs WHERE id = NEW.id)
                BEGIN SELECT RAISE(ABORT, 'Audit logs are append-only'); END
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION reject_audit_log_change()');
        }
    }
};
