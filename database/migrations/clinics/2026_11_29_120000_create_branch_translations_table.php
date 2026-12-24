<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * T02.07 branch translations: the public display name and description of a branch per language.
 * The key is (branch_id, locale_code). The owning clinic is stored too and tied to the branch by
 * a composite foreign key, so a translation can never point at another clinic's branch.
 * Translations are labels, not history, so rows may be removed; identity never changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';

        DB::statement(<<<'SQL'
            CREATE TABLE branch_translations (
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id BIGINT NOT NULL,
                locale_code VARCHAR(20) NOT NULL REFERENCES locales (code) ON UPDATE RESTRICT ON DELETE RESTRICT,
                display_name VARCHAR(180) NOT NULL CHECK (length(trim(display_name)) > 0 AND length(display_name) <= 180),
                public_description TEXT NULL CHECK (public_description IS NULL OR (length(trim(public_description)) > 0 AND length(public_description) <= 4000)),
                PRIMARY KEY (branch_id, locale_code),
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX branch_translations_locale_idx ON branch_translations (locale_code)');
        DB::statement('CREATE INDEX branch_translations_clinic_idx ON branch_translations (clinic_id, branch_id)');

        $operator = $sqlite ? 'IS NOT' : 'IS DISTINCT FROM';
        $identityChanged = collect(['clinic_id', 'branch_id', 'locale_code'])
            ->map(fn (string $column): string => "OLD.{$column} {$operator} NEW.{$column}")->implode(' OR ');

        if ($sqlite) {
            DB::unprepared("CREATE TRIGGER branch_translations_identity BEFORE UPDATE ON branch_translations WHEN {$identityChanged} BEGIN SELECT RAISE(ABORT, 'Branch translation identity is immutable'); END");

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION protect_branch_translations() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF {$identityChanged} THEN
                    RAISE EXCEPTION 'Branch translation identity is immutable' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            \$\$
            SQL);
        DB::statement('CREATE TRIGGER branch_translations_protect BEFORE UPDATE ON branch_translations FOR EACH ROW EXECUTE FUNCTION protect_branch_translations()');
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_translations');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS protect_branch_translations()');
        }
    }
};
