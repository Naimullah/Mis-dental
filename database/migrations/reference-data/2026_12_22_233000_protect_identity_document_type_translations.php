<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            DB::statement('CREATE UNIQUE INDEX document_translation_language_ci ON identity_document_type_translations (document_type_id, lower(locale_code))');
            if (DB::getDriverName() !== 'sqlite') {
                return;
            }

            foreach (['insert', 'update'] as $event) {
                DB::unprepared(<<<SQL
                    CREATE TRIGGER document_translation_text_$event BEFORE $event ON identity_document_type_translations
                    WHEN length(NEW.locale_code) NOT BETWEEN 1 AND 20
                      OR (NEW.help_text IS NOT NULL AND (typeof(NEW.help_text) <> 'text'
                          OR length(NEW.help_text) > 4000 OR instr(NEW.help_text, char(0)) > 0))
                      OR typeof(NEW.display_name) <> 'text'
                      OR length(NEW.display_name) > 160
                      OR length(trim(NEW.display_name, char(9,10,13,32,160,8199,8203,8239,12288))) = 0
                      OR instr(NEW.display_name, char(0)) > 0
                      OR NEW.display_name GLOB ('*[' || char(1) || '-' || char(31) || char(127) || '-' || char(159)
                          || char(8234) || '-' || char(8238) || char(8294) || '-' || char(8297) || ']*')
                      OR (NEW.deleted_at IS NOT NULL AND datetime(NEW.deleted_at) IS NULL)
                    BEGIN SELECT RAISE(ABORT, 'Invalid document type translation'); END;
                    SQL);
            }

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER document_translation_identity BEFORE UPDATE ON identity_document_type_translations
                WHEN OLD.rowid IS NOT NEW.rowid OR OLD.document_type_id IS NOT NEW.document_type_id OR OLD.locale_code IS NOT NEW.locale_code
                  OR (OLD.deleted_at IS NOT NULL AND NEW.deleted_at IS NOT NULL)
                  OR ((OLD.deleted_at IS NOT NULL OR NEW.deleted_at IS NOT NULL) AND (OLD.display_name IS NOT NEW.display_name OR OLD.help_text IS NOT NEW.help_text))
                BEGIN SELECT RAISE(ABORT, 'Retain the translation identity and archived name'); END;

                CREATE TRIGGER document_translation_retain BEFORE DELETE ON identity_document_type_translations
                BEGIN SELECT RAISE(ABORT, 'Retain document type translation history'); END;

                CREATE TRIGGER document_translation_no_replace BEFORE INSERT ON identity_document_type_translations
                WHEN EXISTS (SELECT 1 FROM identity_document_type_translations
                    WHERE (document_type_id = NEW.document_type_id AND lower(locale_code) = lower(NEW.locale_code)) OR rowid = NEW.rowid)
                BEGIN SELECT RAISE(ABORT, 'Cannot replace a document type translation'); END;
                SQL);
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            foreach (['document_translation_text_insert', 'document_translation_text_update', 'document_translation_identity', 'document_translation_retain', 'document_translation_no_replace'] as $guard) {
                DB::statement("DROP TRIGGER IF EXISTS $guard");
            }
        }
        DB::statement('DROP INDEX document_translation_language_ci');
    }
};
