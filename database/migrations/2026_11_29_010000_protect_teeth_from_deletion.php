<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * S03.01 teeth are the shared FDI catalog: identity is already immutable, and now rows can
 * never be removed either, so a tooth that charts will refer to cannot disappear even if its
 * mapping or translation rows were ever cleared. Inserts and name corrections stay possible
 * through migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER teeth_no_delete BEFORE DELETE ON teeth
                BEGIN
                    SELECT RAISE(ABORT, 'Teeth cannot be deleted');
                END
                SQL);

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION refuse_tooth_deletion() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Teeth cannot be deleted' USING ERRCODE = '23514';
            END;
            $$
            SQL);
        DB::statement('CREATE TRIGGER teeth_no_delete BEFORE DELETE ON teeth FOR EACH ROW EXECUTE FUNCTION refuse_tooth_deletion()');
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS teeth_no_delete'.(DB::getDriverName() === 'pgsql' ? ' ON teeth' : ''));

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS refuse_tooth_deletion()');
        }
    }
};
