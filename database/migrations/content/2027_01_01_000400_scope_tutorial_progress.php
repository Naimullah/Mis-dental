<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SQLite validates the step trigger during table renames. Only reinstall the known 193 definition.
    private const STEP_GUARD = <<<'SQL'
        CREATE TRIGGER tutorial_catalog_update BEFORE UPDATE ON tutorial_steps
        WHEN NEW.id IS NOT OLD.id OR NEW.step_code IS NOT OLD.step_code
            OR (OLD.deleted_at IS NOT NULL AND NEW.deleted_at IS NOT NULL)
            OR (NEW.deleted_at IS NOT OLD.deleted_at AND (OLD.is_active OR NEW.is_active OR OLD.sort_order <> NEW.sort_order
                OR OLD.applies_to_role <> NEW.applies_to_role OR OLD.step_code IN ('welcome','clinic.profile','branch.hours','patients.register')
                OR EXISTS (SELECT 1 FROM tutorial_progress WHERE step_code = OLD.step_code)))
            OR (NEW.applies_to_role <> '*' AND NOT EXISTS (SELECT 1 FROM roles WHERE clinic_id IS NULL AND code = NEW.applies_to_role))
        BEGIN SELECT RAISE(ABORT,'Invalid tutorial step change'); END;
        SQL;

    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('Tutorial progress requires the verified SQLite migration.');
        }

        DB::transaction(function (): void {
            if (DB::selectOne(<<<'SQL'
                SELECT 1 FROM tutorial_progress p
                LEFT JOIN tutorial_steps s ON s.step_code = p.step_code
                LEFT JOIN users u ON u.id = p.user_id
                LEFT JOIN clinics c ON c.id = p.clinic_id
                WHERE s.id IS NULL OR s.deleted_at IS NOT NULL OR length(p.step_code) > 40
                   OR u.id IS NULL OR (p.clinic_id IS NULL AND u.scope <> 'platform')
                   OR (p.clinic_id IS NOT NULL AND (c.id IS NULL OR u.scope <> 'clinic'))
                LIMIT 1
                SQL)) {
                throw new RuntimeException('Resolve invalid tutorial progress references before migration.');
            }
            $this->detachStepGuard();
            DB::unprepared(<<<'SQL'
                CREATE TABLE tutorial_progress_next (
                    id INTEGER PRIMARY KEY AUTOINCREMENT CHECK(id > 0),
                    clinic_id BIGINT REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    user_id BIGINT NOT NULL REFERENCES users(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                    step_code VARCHAR(40) NOT NULL REFERENCES tutorial_steps(step_code) ON UPDATE RESTRICT ON DELETE RESTRICT
                        CHECK(length(step_code) BETWEEN 2 AND 40),
                    completed_at DATETIME CHECK(completed_at IS NULL OR datetime(completed_at) IS NOT NULL),
                    deleted_at DATETIME CHECK(deleted_at IS NULL OR (clinic_id IS NOT NULL AND datetime(deleted_at) IS NOT NULL))
                );
                INSERT INTO tutorial_progress_next(id,clinic_id,user_id,step_code,completed_at)
                    SELECT id,clinic_id,user_id,step_code,completed_at FROM tutorial_progress;
                SQL);
            if (DB::table('tutorial_progress_next')->count() !== DB::table('tutorial_progress')->count()
                || DB::selectOne('SELECT * FROM tutorial_progress EXCEPT SELECT id,clinic_id,user_id,step_code,completed_at FROM tutorial_progress_next LIMIT 1')) {
                throw new RuntimeException('Tutorial progress verification failed.');
            }
            DB::unprepared(<<<'SQL'
                DROP TABLE tutorial_progress;
                ALTER TABLE tutorial_progress_next RENAME TO tutorial_progress;
                CREATE UNIQUE INDEX tutorial_progress_clinic_user_step_unique ON tutorial_progress(clinic_id,user_id,step_code);
                CREATE UNIQUE INDEX tutorial_progress_platform_user_step_unique ON tutorial_progress(user_id,step_code) WHERE clinic_id IS NULL;
                CREATE INDEX tutorial_progress_user_index ON tutorial_progress(user_id);
                CREATE INDEX tutorial_progress_step_index ON tutorial_progress(step_code);
                CREATE TRIGGER progress_insert BEFORE INSERT ON tutorial_progress
                WHEN NEW.deleted_at IS NOT NULL
                  OR NOT EXISTS (SELECT 1 FROM users WHERE id=NEW.user_id AND scope=CASE WHEN NEW.clinic_id IS NULL THEN 'platform' ELSE 'clinic' END)
                  OR NOT EXISTS (SELECT 1 FROM tutorial_steps WHERE step_code=NEW.step_code AND deleted_at IS NULL)
                  OR EXISTS (SELECT 1 FROM tutorial_progress WHERE id=NEW.id OR
                    (clinic_id IS NEW.clinic_id AND user_id=NEW.user_id AND step_code=NEW.step_code))
                BEGIN SELECT RAISE(ABORT,'Invalid or duplicate tutorial progress'); END;
                CREATE TRIGGER progress_update BEFORE UPDATE ON tutorial_progress
                WHEN NEW.id IS NOT OLD.id OR NEW.user_id IS NOT OLD.user_id OR NEW.clinic_id IS NOT OLD.clinic_id
                  OR NEW.step_code IS NOT OLD.step_code
                  OR (OLD.deleted_at IS NOT NULL AND NEW.deleted_at IS NOT NULL)
                  OR (NEW.deleted_at IS NOT OLD.deleted_at AND (NEW.completed_at IS NOT OLD.completed_at
                      OR OLD.step_code IN ('welcome','clinic.profile','branch.hours','patients.register')))
                BEGIN SELECT RAISE(ABORT,'Protected tutorial progress'); END;
                CREATE TRIGGER progress_delete BEFORE DELETE ON tutorial_progress
                BEGIN SELECT RAISE(ABORT,'Retain tutorial progress'); END;
                SQL);
            DB::unprepared(self::STEP_GUARD);
        });
    }

    private function detachStepGuard(): void
    {
        $guard = DB::table('sqlite_master')->where('type', 'trigger')->where('name', 'tutorial_catalog_update')->value('sql');
        if (! is_string($guard) || preg_replace('/\s+/', ' ', trim($guard, ';')) !== preg_replace('/\s+/', ' ', trim(self::STEP_GUARD, ';'))) {
            throw new RuntimeException('Apply the tutorial step guard first.');
        }
        DB::statement('DROP TRIGGER tutorial_catalog_update');
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            if (DB::table('tutorial_progress')->exists()) {
                throw new RuntimeException('Retain populated tutorial progress.');
            }
            $this->detachStepGuard();
            Schema::drop('tutorial_progress');
            (require __DIR__.'/2026_11_28_080100_create_tutorial_progress_table.php')->up();
            DB::unprepared(self::STEP_GUARD);
        });
    }
};
