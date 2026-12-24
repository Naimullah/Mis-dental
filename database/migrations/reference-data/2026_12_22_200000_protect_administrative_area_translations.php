<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            DB::statement('CREATE UNIQUE INDEX area_translation_language_ci ON administrative_area_translations (area_id, lower(locale_code))');
            if (DB::getDriverName() !== 'sqlite') {
                return;
            }

            foreach (['insert', 'update'] as $event) {
                DB::unprepared(<<<SQL
                    CREATE TRIGGER area_name_$event BEFORE $event ON administrative_area_translations
                    WHEN length(NEW.locale_code) NOT BETWEEN 1 AND 20
                      OR typeof(NEW.display_name) <> 'text'
                      OR length(NEW.display_name) > 180
                      OR length(trim(NEW.display_name, char(9,10,13,32,160,8199,8203,8239,12288))) = 0
                      OR instr(NEW.display_name, char(0)) > 0
                      OR NEW.display_name GLOB ('*[' || char(1) || '-' || char(31) || char(127) || '-' || char(159)
                          || char(8234) || '-' || char(8238) || char(8294) || '-' || char(8297) || ']*')
                      OR (NEW.deleted_at IS NOT NULL AND datetime(NEW.deleted_at) IS NULL)
                    BEGIN SELECT RAISE(ABORT, 'Invalid administrative area translation'); END;
                    SQL);
            }

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER area_translation_identity BEFORE UPDATE ON administrative_area_translations
                WHEN OLD.area_id IS NOT NEW.area_id OR OLD.locale_code IS NOT NEW.locale_code
                  OR (OLD.deleted_at IS NOT NULL AND NEW.deleted_at IS NOT NULL)
                  OR ((OLD.deleted_at IS NOT NULL OR NEW.deleted_at IS NOT NULL) AND OLD.display_name IS NOT NEW.display_name)
                BEGIN SELECT RAISE(ABORT, 'Retain the translation identity and archived name'); END;

                CREATE TRIGGER area_translation_retain BEFORE DELETE ON administrative_area_translations
                BEGIN SELECT RAISE(ABORT, 'Retain administrative area translation history'); END;

                CREATE TRIGGER area_translation_no_replace BEFORE INSERT ON administrative_area_translations
                WHEN EXISTS (SELECT 1 FROM administrative_area_translations
                    WHERE (area_id = NEW.area_id AND lower(locale_code) = lower(NEW.locale_code)) OR rowid = NEW.rowid)
                BEGIN SELECT RAISE(ABORT, 'Cannot replace an administrative area translation'); END;
                SQL);
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            foreach (['area_name_insert', 'area_name_update', 'area_translation_identity', 'area_translation_retain', 'area_translation_no_replace'] as $guard) {
                DB::statement("DROP TRIGGER IF EXISTS $guard");
            }
        }
        DB::statement('DROP INDEX area_translation_language_ci');
    }
};
