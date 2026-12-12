<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Table 41: the platform catalog of service categories. Deactivated, never deleted; the code never changes. */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        $boolean = $sqlite ? 'CHECK (is_active IN (0, 1)),' : '';

        DB::statement(<<<SQL
            CREATE TABLE service_categories (
                id {$id},
                code VARCHAR(40) NOT NULL CHECK (length(trim(code)) > 0 AND length(code) <= 40),
                name VARCHAR(160) NOT NULL CHECK (length(trim(name)) > 0 AND length(name) <= 160),
                parent_id BIGINT NULL REFERENCES service_categories (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                is_active BOOLEAN NOT NULL DEFAULT TRUE,
                {$boolean}
                CHECK (parent_id IS NULL OR parent_id <> id)
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX service_categories_code_unique ON service_categories (lower(code))');
        DB::statement('CREATE INDEX service_categories_parent_idx ON service_categories (parent_id)');

        // True when the new parent is the category itself or one of its descendants.
        $cycle = 'EXISTS (WITH RECURSIVE chain(id) AS (
                SELECT NEW.parent_id
                UNION SELECT c.parent_id FROM service_categories AS c JOIN chain ON c.id = chain.id WHERE c.parent_id IS NOT NULL
            ) SELECT 1 FROM chain WHERE chain.id = NEW.id)';
        $moved = 'OLD.id <> NEW.id OR OLD.code <> NEW.code';

        if ($sqlite) {
            DB::unprepared("CREATE TRIGGER service_categories_identity BEFORE UPDATE ON service_categories WHEN {$moved}
                BEGIN SELECT RAISE(ABORT, 'A category code cannot change'); END");
            DB::unprepared("CREATE TRIGGER service_categories_cycle BEFORE UPDATE OF parent_id ON service_categories WHEN {$cycle}
                BEGIN SELECT RAISE(ABORT, 'A category cannot be placed under itself'); END");
            DB::unprepared("CREATE TRIGGER service_categories_no_delete BEFORE DELETE ON service_categories
                BEGIN SELECT RAISE(ABORT, 'Service categories are retained'); END");

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_service_categories() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Service categories are retained' USING ERRCODE = '23514';
                END IF;
                IF {$moved} THEN
                    RAISE EXCEPTION 'A category code cannot change' USING ERRCODE = '23514';
                END IF;
                IF NEW.parent_id IS NOT NULL THEN
                    -- Serialize parent changes so two transactions cannot build a cycle together.
                    PERFORM pg_advisory_xact_lock(hashtextextended('service-category-tree', 0));
                    IF {$cycle} THEN
                        RAISE EXCEPTION 'A category cannot be placed under itself' USING ERRCODE = '23514';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER service_categories_guard BEFORE UPDATE OR DELETE ON service_categories
                FOR EACH ROW EXECUTE FUNCTION guard_service_categories();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('service_categories');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION guard_service_categories()');
        }
    }
};
