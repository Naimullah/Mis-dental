<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * P02: the five translation tables reject a blank display name or one longer than the
 * service allows, even when written outside the application. Existing rows must already
 * comply, otherwise nothing is changed.
 */
return new class extends Migration
{
    private const LIMITS = [
        'country_translations' => 160,
        'currency_translations' => 120,
        'license_type_translations' => 180,
        'identity_document_type_translations' => 160,
        'tax_code_translations' => 140,
    ];

    public function up(): void
    {
        foreach (self::LIMITS as $table => $limit) {
            $bad = DB::table($table)->whereRaw('length(trim(display_name)) = 0 OR length(display_name) > ?', [$limit])->count();
            if ($bad > 0) {
                throw new RuntimeException("{$table} has {$bad} rows with a blank or over-long name. Fix them first.");
            }
        }

        $sqlite = DB::getDriverName() === 'sqlite';
        foreach (self::LIMITS as $table => $limit) {
            $invalid = "length(trim(NEW.display_name)) = 0 OR length(NEW.display_name) > {$limit}";
            if (! $sqlite) {
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_name_check CHECK (length(trim(display_name)) > 0 AND length(display_name) <= {$limit})");

                continue;
            }

            // SQLite cannot add a CHECK to an existing table, so triggers enforce it.
            foreach (['INSERT', 'UPDATE'] as $operation) {
                DB::unprepared("CREATE TRIGGER {$table}_name_".strtolower($operation)." BEFORE {$operation} ON {$table} WHEN {$invalid} BEGIN SELECT RAISE(ABORT, 'CHECK constraint failed: {$table}_name_check'); END");
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::LIMITS) as $table) {
            if (DB::getDriverName() === 'sqlite') {
                DB::unprepared("DROP TRIGGER IF EXISTS {$table}_name_insert");
                DB::unprepared("DROP TRIGGER IF EXISTS {$table}_name_update");
            } else {
                DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$table}_name_check");
            }
        }
    }
};
