<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * S03.04 tooth number mappings are read-only reference data: rows are added by migrations and
 * never changed or removed afterwards. A wrong code is corrected by a new migration that
 * drops and recreates these triggers deliberately, not by an in-place edit that would silently
 * relabel teeth in clinical charts. Inserts stay allowed so a new system can be mapped.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            foreach (['UPDATE', 'DELETE'] as $event) {
                DB::unprepared(<<<SQL
                    CREATE TRIGGER tooth_mappings_read_only_{$event} BEFORE {$event} ON tooth_number_mappings
                    BEGIN
                        SELECT RAISE(ABORT, 'Tooth number mappings are read-only');
                    END
                    SQL);
            }

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION refuse_tooth_number_mapping_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Tooth number mappings are read-only' USING ERRCODE = '23514';
            END;
            $$
            SQL);
        foreach (['UPDATE', 'DELETE'] as $event) {
            DB::statement(<<<SQL
                CREATE TRIGGER tooth_mappings_read_only_{$event} BEFORE {$event} ON tooth_number_mappings
                FOR EACH ROW EXECUTE FUNCTION refuse_tooth_number_mapping_change()
                SQL);
        }
    }

    public function down(): void
    {
        foreach (['UPDATE', 'DELETE'] as $event) {
            DB::statement("DROP TRIGGER IF EXISTS tooth_mappings_read_only_{$event}".(DB::getDriverName() === 'pgsql' ? ' ON tooth_number_mappings' : ''));
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS refuse_tooth_number_mapping_change()');
        }
    }
};
