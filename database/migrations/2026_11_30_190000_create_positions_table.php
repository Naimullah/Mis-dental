<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        $boolean = $sqlite ? 'CHECK (is_active IN (0, 1)),' : '';
        DB::statement(<<<SQL
            CREATE TABLE positions (
                id {$id},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                department_id BIGINT NOT NULL,
                title VARCHAR(120) NOT NULL CHECK (length(trim(title)) > 0 AND length(title) <= 120),
                is_active BOOLEAN NOT NULL DEFAULT TRUE,
                {$boolean}
                FOREIGN KEY (clinic_id, department_id) REFERENCES departments(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                UNIQUE (clinic_id, id)
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX positions_department_title_unique ON positions (department_id, lower(title))');
        $identity = 'OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id OR OLD.department_id <> NEW.department_id';
        $hasActive = 'EXISTS (SELECT 1 FROM positions WHERE clinic_id = OLD.clinic_id AND department_id = OLD.id AND is_active)';
        if ($sqlite) {
            $inactiveParent = 'NEW.is_active AND NOT EXISTS (SELECT 1 FROM departments WHERE clinic_id = NEW.clinic_id AND id = NEW.department_id AND is_active)';
            foreach (['insert' => $inactiveParent, 'update' => "{$identity} OR ({$inactiveParent})", 'delete' => '1'] as $event => $condition) {
                DB::unprepared("CREATE TRIGGER positions_guard_{$event} BEFORE {$event} ON positions
                    WHEN {$condition} BEGIN SELECT RAISE(ABORT, 'Invalid position change'); END");
            }
            DB::unprepared("CREATE TRIGGER departments_positions_guard BEFORE UPDATE OF is_active ON departments
                WHEN OLD.is_active AND NOT NEW.is_active AND {$hasActive}
                BEGIN SELECT RAISE(ABORT, 'Department has active positions'); END");

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_positions() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE parent_active BOOLEAN;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Positions are retained' USING ERRCODE = '23514';
                ELSIF TG_OP = 'UPDATE' AND ({$identity}) THEN
                    RAISE EXCEPTION 'Position identity is immutable' USING ERRCODE = '23514';
                END IF;
                IF NEW.is_active THEN
                    SELECT is_active INTO parent_active FROM departments
                        WHERE clinic_id = NEW.clinic_id AND id = NEW.department_id FOR UPDATE;
                    IF parent_active IS NOT TRUE THEN
                        RAISE EXCEPTION 'Position requires an active department' USING ERRCODE = '23514';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE FUNCTION guard_department_positions() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.is_active AND NOT NEW.is_active AND {$hasActive} THEN
                    RAISE EXCEPTION 'Department has active positions' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER positions_guard BEFORE INSERT OR UPDATE OR DELETE ON positions
                FOR EACH ROW EXECUTE FUNCTION guard_positions();
            CREATE TRIGGER departments_positions_guard BEFORE UPDATE OF is_active ON departments
                FOR EACH ROW EXECUTE FUNCTION guard_department_positions();
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER departments_positions_guard');
            Schema::dropIfExists('positions');

            return;
        }

        DB::statement('DROP TRIGGER departments_positions_guard ON departments');
        Schema::dropIfExists('positions');
        DB::statement('DROP FUNCTION guard_department_positions()');
        DB::statement('DROP FUNCTION guard_positions()');
    }
};
