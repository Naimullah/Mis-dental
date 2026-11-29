<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * T01.01 clinic settings belong to one clinic for life: the row's id and clinic cannot be
 * changed and the row cannot be deleted, so settings can never be moved to another clinic or
 * lost. Values are edited in place; a clinic is closed, never deleted.
 */
return new class extends Migration
{
    private const MOVED = 'OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id';

    public function up(): void
    {
        $moved = self::MOVED;

        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared(<<<SQL
                CREATE TRIGGER clinic_settings_identity_immutable BEFORE UPDATE ON clinic_settings
                WHEN {$moved}
                BEGIN
                    SELECT RAISE(ABORT, 'Clinic settings cannot move to another clinic');
                END
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER clinic_settings_no_delete BEFORE DELETE ON clinic_settings
                BEGIN
                    SELECT RAISE(ABORT, 'Clinic settings cannot be deleted');
                END
                SQL);

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION refuse_clinic_settings_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Clinic settings cannot be moved or deleted' USING ERRCODE = '23514';
            END;
            $$
            SQL);
        DB::statement("CREATE TRIGGER clinic_settings_identity_immutable BEFORE UPDATE ON clinic_settings FOR EACH ROW WHEN ({$moved}) EXECUTE FUNCTION refuse_clinic_settings_change()");
        DB::statement('CREATE TRIGGER clinic_settings_no_delete BEFORE DELETE ON clinic_settings FOR EACH ROW EXECUTE FUNCTION refuse_clinic_settings_change()');
    }

    public function down(): void
    {
        $on = DB::getDriverName() === 'pgsql' ? ' ON clinic_settings' : '';
        DB::statement('DROP TRIGGER IF EXISTS clinic_settings_identity_immutable'.$on);
        DB::statement('DROP TRIGGER IF EXISTS clinic_settings_no_delete'.$on);

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS refuse_clinic_settings_change()');
        }
    }
};
