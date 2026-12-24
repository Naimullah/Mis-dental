<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Table 43: the platform catalog of services. Deactivated, never deleted; the code never changes. */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        // SQLite keeps whatever type it is given, so booleans and whole numbers are checked here.
        $types = $sqlite ? "CHECK (is_active IN (0, 1)),
                CHECK (default_duration_minutes IS NULL OR typeof(default_duration_minutes) = 'integer')," : '';

        DB::statement(<<<SQL
            CREATE TABLE services (
                id {$id},
                category_id BIGINT NOT NULL REFERENCES service_categories (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                code VARCHAR(40) NOT NULL CHECK (length(trim(code)) > 0 AND length(code) <= 40),
                name VARCHAR(180) NOT NULL CHECK (length(trim(name)) > 0 AND length(name) <= 180),
                default_duration_minutes SMALLINT NULL,
                is_active BOOLEAN NOT NULL DEFAULT TRUE,
                {$types}
                CHECK (default_duration_minutes IS NULL OR default_duration_minutes BETWEEN 1 AND 1440)
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX services_code_unique ON services (lower(code))');
        DB::statement('CREATE INDEX services_category_idx ON services (category_id)');

        $moved = 'OLD.id <> NEW.id OR OLD.code <> NEW.code';

        if ($sqlite) {
            DB::unprepared("CREATE TRIGGER services_identity BEFORE UPDATE ON services WHEN {$moved}
                BEGIN SELECT RAISE(ABORT, 'A service code cannot change'); END");
            DB::unprepared("CREATE TRIGGER services_no_delete BEFORE DELETE ON services
                BEGIN SELECT RAISE(ABORT, 'Services are retained'); END");

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_services() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Services are retained' USING ERRCODE = '23514';
                END IF;
                IF {$moved} THEN
                    RAISE EXCEPTION 'A service code cannot change' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER services_guard BEFORE UPDATE OR DELETE ON services
                FOR EACH ROW EXECUTE FUNCTION guard_services();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('services');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION guard_services()');
        }
    }
};
