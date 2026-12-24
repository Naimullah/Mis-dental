<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Table 28: a clinic translation keeps its clinic and language, as branch and HR translations do. */
return new class extends Migration
{
    public function up(): void
    {
        $moved = 'OLD.clinic_id <> NEW.clinic_id OR OLD.locale_code <> NEW.locale_code';

        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER clinic_translations_identity BEFORE UPDATE ON clinic_translations WHEN {$moved}
                BEGIN SELECT RAISE(ABORT, 'A translation cannot move'); END");

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_clinic_translations() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF {$moved} THEN RAISE EXCEPTION 'A translation cannot move' USING ERRCODE = '23514'; END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER clinic_translations_identity BEFORE UPDATE ON clinic_translations
                FOR EACH ROW EXECUTE FUNCTION guard_clinic_translations();
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS clinic_translations_identity');

            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS clinic_translations_identity ON clinic_translations;
            DROP FUNCTION IF EXISTS guard_clinic_translations();');
    }
};
