<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A branch may newly select only a clinic-wide print template or its own branch's.
 * A selection that already exists is left as it is; a template's branch never changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'pgsql'], true)) {
            throw new RuntimeException('Branch settings require SQLite or PostgreSQL.');
        }

        $foreign = 'SELECT 1 FROM document_templates WHERE id = NEW.print_template_id AND branch_id IS NOT NULL AND branch_id <> NEW.branch_id';
        $message = 'A branch cannot use another branch\'\'s print template';

        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER branch_settings_template_insert BEFORE INSERT ON branch_settings
                WHEN EXISTS ({$foreign}) BEGIN SELECT RAISE(ABORT, '{$message}'); END");
            DB::unprepared("CREATE TRIGGER branch_settings_template_update BEFORE UPDATE OF print_template_id ON branch_settings
                WHEN OLD.print_template_id IS NOT NEW.print_template_id AND EXISTS ({$foreign}) BEGIN SELECT RAISE(ABORT, '{$message}'); END");

            return;
        }

        DB::unprepared("CREATE FUNCTION check_branch_print_template() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF (TG_OP = 'INSERT' OR OLD.print_template_id IS DISTINCT FROM NEW.print_template_id) AND EXISTS ({$foreign}) THEN
                    RAISE EXCEPTION '{$message}' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER branch_settings_template BEFORE INSERT OR UPDATE ON branch_settings
                FOR EACH ROW EXECUTE FUNCTION check_branch_print_template();");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS branch_settings_template_insert');
            DB::unprepared('DROP TRIGGER IF EXISTS branch_settings_template_update');

            return;
        }
        DB::unprepared('DROP TRIGGER IF EXISTS branch_settings_template ON branch_settings');
        DB::unprepared('DROP FUNCTION IF EXISTS check_branch_print_template()');
    }
};
