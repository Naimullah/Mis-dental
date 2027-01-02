<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Historical findings are sealed with zero links. Correct by withdrawal and a new finding.
        DB::statement('ALTER TABLE dental_findings ADD COLUMN surface_count INTEGER NOT NULL DEFAULT 0 CHECK (surface_count BETWEEN 0 AND 32 AND (surface_count = 0 OR tooth_id IS NOT NULL))');
        DB::statement(<<<'SQL'
            CREATE TABLE dental_finding_surfaces (
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON DELETE RESTRICT,
                finding_id BIGINT NOT NULL,
                surface_id BIGINT NOT NULL REFERENCES tooth_surfaces(id) ON DELETE RESTRICT,
                PRIMARY KEY (finding_id, surface_id),
                FOREIGN KEY (clinic_id, finding_id) REFERENCES dental_findings(clinic_id, id) ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX finding_surfaces_clinic ON dental_finding_surfaces (clinic_id, finding_id)');
        DB::statement('CREATE INDEX finding_surfaces_surface ON dental_finding_surfaces (surface_id)');
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER finding_surface_count BEFORE UPDATE OF surface_count ON dental_findings
                WHEN NEW.surface_count <> OLD.surface_count BEGIN SELECT RAISE(ABORT,'Immutable surface count'); END;
                CREATE TRIGGER finding_surface_add BEFORE INSERT ON dental_finding_surfaces
                WHEN NOT EXISTS (SELECT 1 FROM dental_findings f WHERE f.id=NEW.finding_id AND f.clinic_id=NEW.clinic_id
                    AND f.status='recorded' AND f.tooth_id IS NOT NULL
                    AND f.surface_count > (SELECT count(*) FROM dental_finding_surfaces s WHERE s.finding_id=f.id))
                BEGIN SELECT RAISE(ABORT,'Invalid or sealed finding'); END;
                CREATE TRIGGER finding_surface_fixed BEFORE UPDATE ON dental_finding_surfaces
                BEGIN SELECT RAISE(ABORT,'Immutable finding surface'); END;
                CREATE TRIGGER finding_surface_history BEFORE DELETE ON dental_finding_surfaces
                BEGIN SELECT RAISE(ABORT,'Retain finding surfaces'); END;
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::table('dental_finding_surfaces')->exists() || DB::table('dental_findings')->where('surface_count', '>', 0)->exists()) {
            throw new RuntimeException('Cannot discard clinical surface history.');
        }
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER finding_surface_count');
        }
        Schema::drop('dental_finding_surfaces');
        DB::statement('ALTER TABLE dental_findings DROP COLUMN surface_count');
    }
};
