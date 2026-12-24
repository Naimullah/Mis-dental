<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * P05.01: roles.clinic_id now points at clinics.id (delete and update restricted).
 *
 * PostgreSQL gets a real foreign key. SQLite cannot add one to the existing roles table
 * without rebuilding it (which would drop its CHECK constraints), so the same rule is
 * enforced there with triggers. Nothing changes if any role already points at a clinic
 * that does not exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        $orphans = DB::table('roles')
            ->whereNotNull('clinic_id')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('clinics')->whereColumn('clinics.id', 'roles.clinic_id'))
            ->count();

        if ($orphans > 0) {
            throw new RuntimeException("{$orphans} role(s) point at clinics that do not exist; fix them before linking roles to clinics.");
        }

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE roles ADD CONSTRAINT roles_clinic_fk FOREIGN KEY (clinic_id) REFERENCES clinics (id) ON DELETE RESTRICT ON UPDATE RESTRICT');

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER roles_clinic_fk_insert BEFORE INSERT ON roles
            WHEN NEW.clinic_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM clinics WHERE id = NEW.clinic_id)
            BEGIN SELECT RAISE(ABORT, 'FOREIGN KEY constraint failed: roles.clinic_id'); END;
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER roles_clinic_fk_update BEFORE UPDATE OF clinic_id ON roles
            WHEN NEW.clinic_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM clinics WHERE id = NEW.clinic_id)
            BEGIN SELECT RAISE(ABORT, 'FOREIGN KEY constraint failed: roles.clinic_id'); END;
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER clinics_roles_restrict_delete BEFORE DELETE ON clinics
            WHEN EXISTS (SELECT 1 FROM roles WHERE clinic_id = OLD.id)
            BEGIN SELECT RAISE(ABORT, 'FOREIGN KEY constraint failed: roles.clinic_id'); END;
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER clinics_roles_restrict_update BEFORE UPDATE OF id ON clinics
            WHEN EXISTS (SELECT 1 FROM roles WHERE clinic_id = OLD.id)
            BEGIN SELECT RAISE(ABORT, 'FOREIGN KEY constraint failed: roles.clinic_id'); END;
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE roles DROP CONSTRAINT IF EXISTS roles_clinic_fk');

            return;
        }

        foreach (['roles_clinic_fk_insert', 'roles_clinic_fk_update', 'clinics_roles_restrict_delete', 'clinics_roles_restrict_update'] as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }
    }
};
