<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Tutorial normalization currently requires SQLite.');
        }

        DB::transaction(function (): void {
            if (Schema::hasTable('tutorial_steps_legacy') || Schema::hasTable('tutorial_step_translations')
                || DB::table('roles')->where('code', '*')->exists()
                || DB::selectOne(<<<'SQL'
                    SELECT 1 FROM tutorial_steps s
                    WHERE id <= 0 OR length(step_code) > 40 OR length(locale_code) > 20
                       OR length(title) > 180 OR length(description) > 4000 OR length(applies_to_role) > 160
                       OR NOT EXISTS (SELECT 1 FROM locales l WHERE l.code = s.locale_code)
                       OR (s.applies_to_role IS NOT NULL AND NOT EXISTS (
                           SELECT 1 FROM roles r WHERE r.clinic_id IS NULL AND r.code = s.applies_to_role))
                    LIMIT 1
                    SQL)
                || DB::selectOne(<<<'SQL'
                    SELECT 1 FROM tutorial_steps GROUP BY step_code
                    HAVING count(DISTINCT sort_order) > 1 OR count(DISTINCT is_active) > 1
                       OR count(DISTINCT coalesce(applies_to_role, '*')) > 1 OR count(DISTINCT locale_code) <> count(*)
                    LIMIT 1
                    SQL)) {
                throw new RuntimeException('Resolve incompatible tutorial data before normalization.');
            }

            DB::unprepared(<<<'SQL'
                ALTER TABLE tutorial_steps RENAME TO tutorial_steps_legacy;
                CREATE TABLE tutorial_steps (
                    id INTEGER PRIMARY KEY AUTOINCREMENT CHECK (id > 0),
                    step_code VARCHAR(40) NOT NULL UNIQUE CHECK (length(step_code) BETWEEN 2 AND 40
                        AND step_code GLOB '[a-z]*' AND step_code NOT GLOB '*[^a-z0-9_.]*' AND instr(step_code,char(0)) = 0),
                    sort_order BIGINT NOT NULL DEFAULT 0 CHECK (typeof(sort_order) = 'integer' AND sort_order BETWEEN 0 AND 9999),
                    applies_to_role VARCHAR(160) NOT NULL DEFAULT '*' CHECK (length(trim(applies_to_role)) BETWEEN 1 AND 160
                        AND length(applies_to_role) <= 160 AND instr(applies_to_role,char(0)) = 0),
                    is_active BOOLEAN NOT NULL DEFAULT 1 CHECK (is_active IN (0,1)),
                    deleted_at DATETIME CHECK (deleted_at IS NULL OR (is_active = 0 AND datetime(deleted_at,'+0 seconds') IS deleted_at))
                );
                CREATE INDEX tutorial_catalog_listing ON tutorial_steps(deleted_at,is_active,sort_order,step_code);
                CREATE TABLE tutorial_step_translations (
                    id INTEGER PRIMARY KEY AUTOINCREMENT CHECK (id > 0),
                    tutorial_step_id BIGINT NOT NULL REFERENCES tutorial_steps(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    locale_code VARCHAR(20) NOT NULL REFERENCES locales(code) ON UPDATE RESTRICT ON DELETE RESTRICT
                        CHECK (length(locale_code) BETWEEN 1 AND 20),
                    title VARCHAR(180) NOT NULL CHECK (length(title) <= 180 AND length(trim(title,char(9,10,13,32))) > 0 AND instr(title,char(0)) = 0),
                    description TEXT CHECK (description IS NULL OR (length(description) <= 4000 AND instr(description,char(0)) = 0)),
                    UNIQUE(tutorial_step_id,locale_code)
                );
                CREATE INDEX tutorial_translations_locale ON tutorial_step_translations(locale_code);

                INSERT INTO tutorial_steps(id,step_code,sort_order,applies_to_role,is_active)
                    SELECT min(id),step_code,sort_order,coalesce(applies_to_role,'*'),is_active
                    FROM tutorial_steps_legacy GROUP BY step_code,sort_order,applies_to_role,is_active;
                INSERT INTO tutorial_step_translations(id,tutorial_step_id,locale_code,title,description)
                    SELECT l.id,s.id,l.locale_code,l.title,l.description
                    FROM tutorial_steps_legacy l JOIN tutorial_steps s ON s.step_code = l.step_code;

                CREATE TRIGGER tutorial_catalog_insert BEFORE INSERT ON tutorial_steps
                WHEN NEW.deleted_at IS NOT NULL OR EXISTS (SELECT 1 FROM tutorial_steps WHERE id = NEW.id OR step_code = NEW.step_code)
                    OR (NEW.applies_to_role <> '*' AND NOT EXISTS (SELECT 1 FROM roles WHERE clinic_id IS NULL AND code = NEW.applies_to_role))
                BEGIN SELECT RAISE(ABORT,'Invalid tutorial step'); END;
                CREATE TRIGGER tutorial_catalog_update BEFORE UPDATE ON tutorial_steps
                WHEN NEW.id IS NOT OLD.id OR NEW.step_code IS NOT OLD.step_code
                    OR (OLD.deleted_at IS NOT NULL AND NEW.deleted_at IS NOT NULL)
                    OR (NEW.deleted_at IS NOT OLD.deleted_at AND (OLD.is_active OR NEW.is_active OR OLD.sort_order <> NEW.sort_order
                        OR OLD.applies_to_role <> NEW.applies_to_role OR OLD.step_code IN ('welcome','clinic.profile','branch.hours','patients.register')
                        OR EXISTS (SELECT 1 FROM tutorial_progress WHERE step_code = OLD.step_code)))
                    OR (NEW.applies_to_role <> '*' AND NOT EXISTS (SELECT 1 FROM roles WHERE clinic_id IS NULL AND code = NEW.applies_to_role))
                BEGIN SELECT RAISE(ABORT,'Invalid tutorial step change'); END;
                CREATE TRIGGER tutorial_catalog_delete BEFORE DELETE ON tutorial_steps
                BEGIN SELECT RAISE(ABORT,'Tutorial history is retained'); END;
                CREATE TRIGGER tutorial_translation_insert BEFORE INSERT ON tutorial_step_translations
                WHEN EXISTS (SELECT 1 FROM tutorial_step_translations WHERE id = NEW.id OR
                    (tutorial_step_id = NEW.tutorial_step_id AND locale_code = NEW.locale_code))
                    OR NOT EXISTS (SELECT 1 FROM tutorial_steps WHERE id = NEW.tutorial_step_id AND deleted_at IS NULL)
                BEGIN SELECT RAISE(ABORT,'Invalid tutorial translation'); END;
                CREATE TRIGGER tutorial_translation_update BEFORE UPDATE ON tutorial_step_translations
                WHEN NEW.id IS NOT OLD.id OR NEW.tutorial_step_id IS NOT OLD.tutorial_step_id OR NEW.locale_code IS NOT OLD.locale_code
                    OR EXISTS (SELECT 1 FROM tutorial_steps WHERE id = OLD.tutorial_step_id AND deleted_at IS NOT NULL)
                BEGIN SELECT RAISE(ABORT,'Invalid tutorial translation change'); END;
                CREATE TRIGGER tutorial_translation_delete BEFORE DELETE ON tutorial_step_translations
                BEGIN SELECT RAISE(ABORT,'Tutorial translations are retained'); END;
                CREATE TRIGGER tutorial_legacy_insert BEFORE INSERT ON tutorial_steps_legacy
                BEGIN SELECT RAISE(ABORT,'Read-only tutorial archive'); END;
                CREATE TRIGGER tutorial_legacy_update BEFORE UPDATE ON tutorial_steps_legacy
                BEGIN SELECT RAISE(ABORT,'Read-only tutorial archive'); END;
                CREATE TRIGGER tutorial_legacy_delete BEFORE DELETE ON tutorial_steps_legacy
                BEGIN SELECT RAISE(ABORT,'Read-only tutorial archive'); END;
                SQL);

            if (DB::selectOne(<<<'SQL'
                SELECT 1 FROM tutorial_steps_legacy l
                LEFT JOIN tutorial_step_translations t ON t.id = l.id
                LEFT JOIN tutorial_steps s ON s.id = t.tutorial_step_id
                WHERE s.step_code IS NOT l.step_code OR s.sort_order IS NOT l.sort_order OR s.is_active IS NOT l.is_active
                    OR s.applies_to_role IS NOT coalesce(l.applies_to_role,'*') OR t.locale_code IS NOT l.locale_code
                    OR t.title IS NOT l.title OR t.description IS NOT l.description
                    OR s.id IS NOT (SELECT min(id) FROM tutorial_steps_legacy WHERE step_code = l.step_code)
                LIMIT 1
                SQL)
                || DB::table('tutorial_steps_legacy')->count() !== DB::table('tutorial_step_translations')->count()
                || DB::table('tutorial_steps_legacy')->distinct()->count('step_code') !== DB::table('tutorial_steps')->count()) {
                throw new RuntimeException('Tutorial normalization verification failed.');
            }
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            if (DB::table('tutorial_steps')->exists() || DB::table('tutorial_steps_legacy')->exists()) {
                throw new RuntimeException('Retain populated tutorial history.');
            }
            Schema::drop('tutorial_step_translations');
            Schema::drop('tutorial_steps');
            foreach (['insert', 'update', 'delete'] as $action) {
                DB::statement('DROP TRIGGER tutorial_legacy_'.$action);
            }
            Schema::rename('tutorial_steps_legacy', 'tutorial_steps');
        });
    }
};
