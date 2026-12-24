<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Table 092. Additive database rules for identity document types; no column changes and no `deleted_at`
 * (types are deactivated, never deleted, because patient documents keep their type for retention).
 *
 * SQLite only, like the other catalog guards (country_locales, administrative_areas): the code format, a non-blank
 * name (no NUL), a bounded optional pattern, a real 0/1 flag, fixed identity, no delete or replace, and no reactivation
 * inside an inactive country. The database never runs the pattern; the application does (SafeDocumentPattern).
 * The PostgreSQL branch is not written here and stays untested until an approved disposable database exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        foreach (['insert', 'update'] as $event) {
            DB::unprepared(<<<SQL
                CREATE TRIGGER identity_document_types_validate_$event BEFORE $event ON identity_document_types
                WHEN NEW.is_active IS NOT 0 AND NEW.is_active IS NOT 1
                  OR NEW.country_code IS NULL OR NEW.country_code NOT GLOB '[A-Z][A-Z]'
                  OR NEW.code IS NULL OR length(NEW.code) NOT BETWEEN 1 AND 40
                  OR NEW.code NOT GLOB '[A-Z]*' OR NEW.code GLOB '*[^A-Z0-9_-]*'
                  OR instr(CAST(NEW.code AS BLOB), x'00') > 0 OR instr(CAST(NEW.name AS BLOB), x'00') > 0
                  OR instr(CAST(NEW.optional_format_regex AS BLOB), x'00') > 0
                  OR NEW.name IS NULL OR length(trim(NEW.name, char(9,10,13,32,160))) NOT BETWEEN 1 AND 120
                  OR instr(NEW.name, char(9)) > 0 OR instr(NEW.name, char(10)) > 0 OR instr(NEW.name, char(13)) > 0
                  OR (NEW.optional_format_regex IS NOT NULL
                      AND length(NEW.optional_format_regex) NOT BETWEEN 1 AND 200)
                BEGIN SELECT RAISE(ABORT, 'Invalid identity document type'); END;
                SQL);
        }

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER identity_document_types_no_delete BEFORE DELETE ON identity_document_types
            BEGIN SELECT RAISE(ABORT, 'Deactivate identity document types instead'); END;

            CREATE TRIGGER identity_document_types_no_replace BEFORE INSERT ON identity_document_types
            WHEN EXISTS (SELECT 1 FROM identity_document_types WHERE id = NEW.id)
              OR EXISTS (SELECT 1 FROM identity_document_types WHERE country_code = NEW.country_code AND code = NEW.code)
            BEGIN SELECT RAISE(ABORT, 'UNIQUE constraint failed: identity_document_types.country_code, identity_document_types.code'); END;

            CREATE TRIGGER identity_document_types_identity BEFORE UPDATE ON identity_document_types
            WHEN OLD.id IS NOT NEW.id OR OLD.country_code IS NOT NEW.country_code OR OLD.code IS NOT NEW.code
            BEGIN SELECT RAISE(ABORT, 'Identity document type identity is fixed'); END;

            CREATE TRIGGER identity_document_types_country_active BEFORE UPDATE OF is_active ON identity_document_types
            WHEN OLD.is_active = 0 AND NEW.is_active = 1
              AND EXISTS (SELECT 1 FROM countries WHERE iso2 = NEW.country_code AND is_active = 0)
            BEGIN SELECT RAISE(ABORT, 'Country is inactive'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        foreach (['validate_insert', 'validate_update', 'no_delete', 'no_replace', 'identity', 'country_active'] as $guard) {
            DB::statement("DROP TRIGGER IF EXISTS identity_document_types_$guard");
        }
    }
};
