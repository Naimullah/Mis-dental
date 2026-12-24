<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const DISABLED = 'CHECK (cross_branch_patient_access_enabled = FALSE)';

    private const BOOLEAN = 'CHECK (cross_branch_patient_access_enabled IN (FALSE, TRUE))';

    public function up(): void
    {
        $this->replaceConstraint(self::DISABLED, self::BOOLEAN);
    }

    public function down(): void
    {
        $this->replaceConstraint(self::BOOLEAN, self::DISABLED);
    }

    private function replaceConstraint(string $before, string $after): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE clinic_settings DROP CONSTRAINT clinic_settings_cross_branch_patient_access_enabled_check');
            DB::statement('ALTER TABLE clinic_settings ADD CONSTRAINT clinic_settings_cross_branch_patient_access_enabled_check '.$after);

            return;
        }

        if (DB::getDriverName() !== 'sqlite' || (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys !== 1) {
            throw new RuntimeException('Clinic settings migration requires SQLite with foreign keys enabled.');
        }

        DB::transaction(function () use ($before, $after): void {
            if ($after === self::DISABLED && DB::table('clinic_settings')->where('cross_branch_patient_access_enabled', true)->exists()) {
                throw new RuntimeException('Disable cross-branch access through audited clinic settings before rolling back.');
            }

            // Dropping a referenced table can cascade even inside a transaction.
            $incoming = DB::selectOne(<<<'SQL'
                SELECT 1 FROM sqlite_schema AS child, pragma_foreign_key_list(child.name) AS fk
                WHERE child.type = 'table' AND lower(fk."table") = 'clinic_settings'
                LIMIT 1
                SQL);
            if ($incoming !== null) {
                throw new RuntimeException('Cannot safely rebuild clinic settings with incoming foreign keys.');
            }

            $schema = DB::table('sqlite_schema')->where('name', 'clinic_settings')->where('type', 'table')->value('sql');
            if (! is_string($schema) || substr_count($schema, $before) !== 1) {
                throw new RuntimeException('Unexpected clinic settings constraint definition.');
            }
            $create = preg_replace('/\ACREATE TABLE "?clinic_settings"?\s*\(/i', 'CREATE TABLE clinic_settings_rebuild (', $schema, 1, $renamed);
            if ($create === null || $renamed !== 1) {
                throw new RuntimeException('Unexpected clinic settings table definition.');
            }

            $objects = DB::table('sqlite_schema')->where('tbl_name', 'clinic_settings')
                ->whereIn('type', ['index', 'trigger'])->whereNotNull('sql')->orderBy('rowid')->pluck('sql');
            $sequence = DB::table('sqlite_sequence')->where('name', 'clinic_settings')->value('seq');
            $columns = DB::query()->fromRaw("pragma_table_xinfo('clinic_settings')")
                ->where('hidden', 0)->orderBy('cid')->pluck('name')
                ->map(fn (string $column) => '"'.str_replace('"', '""', $column).'"')->implode(', ');

            DB::statement(str_replace($before, $after, $create));
            DB::statement("INSERT INTO clinic_settings_rebuild ($columns) SELECT $columns FROM clinic_settings");
            DB::statement('DROP TABLE clinic_settings');
            DB::statement('ALTER TABLE clinic_settings_rebuild RENAME TO clinic_settings');
            if ($sequence !== null) {
                DB::table('sqlite_sequence')->updateOrInsert(['name' => 'clinic_settings'], ['seq' => $sequence]);
            }
            foreach ($objects as $sql) {
                DB::statement($sql);
            }
            if (DB::select('PRAGMA foreign_key_check(clinic_settings)') !== []) {
                throw new RuntimeException('Clinic settings foreign key verification failed.');
            }
        });
    }
};
