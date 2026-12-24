<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const REFERENCES = [
        'administrative_area_translations' => 'area_id',
        'public_holidays' => 'administrative_area_id',
        'clinic_addresses' => 'administrative_area_id',
        'branch_addresses' => 'administrative_area_id',
        'patient_addresses' => 'administrative_area_id',
    ];

    public function up(): void
    {
        DB::transaction(function (): void {
            Schema::table('administrative_areas', function (Blueprint $table): void {
                $table->softDeletesTz();
            });
            DB::statement('CREATE UNIQUE INDEX areas_country_code_ci ON administrative_areas (country_code, upper(area_code)) WHERE area_code IS NOT NULL');
            if (DB::getDriverName() === 'sqlite') {
                $this->sqliteGuards();
            }
        });
    }

    private function sqliteGuards(): void
    {
        foreach (['insert', 'update'] as $event) {
            DB::unprepared(<<<SQL
                CREATE TRIGGER areas_validate_$event BEFORE $event ON administrative_areas
                WHEN NEW.is_active NOT IN (0, 1)
                  OR length(trim(NEW.canonical_name, char(9,10,13,32,160))) NOT BETWEEN 1 AND 160
                  OR length(NEW.level_code) NOT BETWEEN 1 AND 40 OR NEW.level_code NOT GLOB '[a-z]*'
                  OR NEW.level_code GLOB '*[^a-z0-9_-]*'
                  OR (NEW.area_code IS NOT NULL AND (length(NEW.area_code) NOT BETWEEN 1 AND 50
                      OR NEW.area_code NOT GLOB '[A-Za-z0-9]*' OR NEW.area_code GLOB '*[^A-Za-z0-9._-]*'))
                  OR (NEW.deleted_at IS NOT NULL AND (NEW.is_active <> 0 OR datetime(NEW.deleted_at) IS NULL))
                  OR (NEW.parent_id IS NOT NULL AND (
                      NEW.parent_id = NEW.id OR NOT EXISTS (
                          SELECT 1 FROM administrative_areas p WHERE p.id = NEW.parent_id
                          AND p.country_code = NEW.country_code AND p.deleted_at IS NULL
                          AND (NEW.is_active = 0 OR p.is_active = 1))))
                BEGIN SELECT RAISE(ABORT, 'Invalid administrative area'); END;
                SQL);
        }

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER areas_no_delete BEFORE DELETE ON administrative_areas
            BEGIN SELECT RAISE(ABORT, 'Archive administrative areas instead'); END;

            CREATE TRIGGER areas_no_replace BEFORE INSERT ON administrative_areas
            WHEN NEW.deleted_at IS NOT NULL OR EXISTS (SELECT 1 FROM administrative_areas
                WHERE id = NEW.id OR (country_code = NEW.country_code AND upper(area_code) = upper(NEW.area_code)))
            BEGIN SELECT RAISE(ABORT, 'Cannot replace an administrative area'); END;

            CREATE TRIGGER areas_identity BEFORE UPDATE ON administrative_areas
            WHEN OLD.id IS NOT NEW.id OR OLD.country_code IS NOT NEW.country_code
              OR (OLD.country_code = 'AF' AND upper(OLD.area_code) IN ('BDS','BDG','BGL','BAL','BAM','DAY','FRA','FYB','GHA','GHO','HEL','HER','JOW','KAB','KAN','KAP','KHO','KNR','KDZ','LAG','LOG','NAN','NIM','NUR','PIA','PKA','PAN','PAR','SAM','SAR','TAK','URU','WAR','ZAB')
                AND (OLD.area_code IS NOT NEW.area_code OR NEW.deleted_at IS NOT NULL))
              OR ((OLD.deleted_at IS NOT NULL OR NEW.deleted_at IS NOT NULL) AND (
                   OLD.deleted_at IS NEW.deleted_at OR OLD.is_active <> 0 OR NEW.is_active <> 0
                   OR OLD.area_code IS NOT NEW.area_code OR OLD.canonical_name IS NOT NEW.canonical_name
                   OR OLD.parent_id IS NOT NEW.parent_id OR OLD.level_code IS NOT NEW.level_code))
              OR EXISTS (SELECT 1 FROM administrative_areas c WHERE c.parent_id = OLD.id
                  AND (NEW.deleted_at IS NOT NULL OR (NEW.is_active = 0 AND c.is_active = 1)))
            BEGIN SELECT RAISE(ABORT, 'Protected area or dependent children'); END;

            CREATE TRIGGER areas_no_cycle BEFORE UPDATE OF parent_id ON administrative_areas
            WHEN NEW.parent_id IS NOT NULL AND EXISTS (
                WITH RECURSIVE ancestors(id) AS (
                    SELECT NEW.parent_id UNION
                    SELECT a.parent_id FROM administrative_areas a JOIN ancestors p ON a.id = p.id
                ) SELECT 1 FROM ancestors WHERE id = OLD.id)
            BEGIN SELECT RAISE(ABORT, 'Area hierarchy cycle'); END;
            SQL);

        foreach (self::REFERENCES as $table => $column) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            DB::unprepared(<<<SQL
                CREATE TRIGGER areas_retain_$table BEFORE UPDATE OF deleted_at ON administrative_areas
                WHEN NEW.deleted_at IS NOT NULL AND EXISTS (SELECT 1 FROM $table WHERE $column = OLD.id)
                BEGIN SELECT RAISE(ABORT, 'Administrative area in use'); END;
                SQL);
            foreach (['insert' => 'INSERT', 'update' => "UPDATE OF $column"] as $name => $event) {
                DB::unprepared(<<<SQL
                    CREATE TRIGGER areas_{$table}_$name BEFORE $event ON $table
                    WHEN EXISTS (SELECT 1 FROM administrative_areas WHERE id = NEW.$column AND deleted_at IS NOT NULL)
                    BEGIN SELECT RAISE(ABORT, 'Archived administrative area'); END;
                    SQL);
            }
        }
    }

    public function down(): void
    {
        if (DB::table('administrative_areas')->whereNotNull('deleted_at')->exists()) {
            throw new RuntimeException('Cannot discard archived area history.');
        }
        if (DB::getDriverName() === 'sqlite') {
            foreach (array_keys(self::REFERENCES) as $table) {
                foreach (["retain_$table", "{$table}_insert", "{$table}_update"] as $guard) {
                    DB::statement("DROP TRIGGER IF EXISTS areas_$guard");
                }
            }
            foreach (['validate_insert', 'validate_update', 'no_delete', 'no_replace', 'identity', 'no_cycle'] as $guard) {
                DB::statement("DROP TRIGGER IF EXISTS areas_$guard");
            }
        }
        DB::statement('DROP INDEX areas_country_code_ci');
        Schema::table('administrative_areas', fn (Blueprint $table) => $table->dropSoftDeletes());
    }
};
