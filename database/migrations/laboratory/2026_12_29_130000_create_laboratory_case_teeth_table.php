<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Table 152: the teeth one laboratory case is for. Links change only while the case is ordered; removed, never deleted. */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'pgsql'], true)) {
            throw new RuntimeException('Laboratory case teeth require SQLite or PostgreSQL.');
        }
        $sqlite = $driver === 'sqlite';
        $timestamp = $sqlite ? 'DATETIME' : 'TIMESTAMP WITH TIME ZONE';
        // Without a rowid, INSERT OR REPLACE can only collide on the key the guard watches.
        $options = $sqlite ? 'WITHOUT ROWID' : '';

        DB::statement(<<<SQL
            CREATE TABLE laboratory_case_teeth (
                case_id BIGINT NOT NULL,
                tooth_id BIGINT NOT NULL REFERENCES teeth (id) ON DELETE RESTRICT,
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON DELETE RESTRICT,
                deleted_at {$timestamp},
                PRIMARY KEY (case_id, tooth_id),
                FOREIGN KEY (clinic_id, case_id) REFERENCES laboratory_cases (clinic_id, id) ON DELETE RESTRICT
            ) {$options}
            SQL);
        DB::statement('CREATE INDEX laboratory_case_teeth_case ON laboratory_case_teeth (clinic_id, case_id)');
        DB::statement('CREATE INDEX laboratory_case_teeth_tooth ON laboratory_case_teeth (tooth_id)');

        // Teeth are part of the instructions, so they freeze with them once the case is sent.
        $ordered = "EXISTS (SELECT 1 FROM laboratory_cases WHERE id = NEW.case_id AND clinic_id = NEW.clinic_id AND status = 'ordered')";
        $different = $sqlite ? 'IS NOT' : 'IS DISTINCT FROM';
        $badInsert = "NOT {$ordered} OR NEW.deleted_at IS NOT NULL";
        $badUpdate = "NEW.case_id {$different} OLD.case_id OR NEW.tooth_id {$different} OLD.tooth_id
            OR NEW.clinic_id {$different} OLD.clinic_id OR NOT {$ordered}";

        if ($sqlite) {
            DB::unprepared("CREATE TRIGGER laboratory_case_teeth_new BEFORE INSERT ON laboratory_case_teeth WHEN {$badInsert}
                BEGIN SELECT RAISE(ABORT, 'Invalid laboratory case tooth'); END");
            DB::unprepared("CREATE TRIGGER laboratory_case_teeth_guard BEFORE UPDATE ON laboratory_case_teeth WHEN {$badUpdate}
                BEGIN SELECT RAISE(ABORT, 'Invalid laboratory case tooth change'); END");
            DB::unprepared("CREATE TRIGGER laboratory_case_teeth_no_delete BEFORE DELETE ON laboratory_case_teeth
                BEGIN SELECT RAISE(ABORT, 'Laboratory case teeth are retained'); END");
            // INSERT OR REPLACE would otherwise remove a row without firing the delete guard.
            DB::unprepared("CREATE TRIGGER laboratory_case_teeth_no_replace BEFORE INSERT ON laboratory_case_teeth
                WHEN EXISTS (SELECT 1 FROM laboratory_case_teeth WHERE case_id = NEW.case_id AND tooth_id = NEW.tooth_id)
                BEGIN SELECT RAISE(ABORT, 'Laboratory case tooth already exists'); END");
        } else {
            DB::unprepared("CREATE FUNCTION guard_laboratory_case_teeth() RETURNS trigger LANGUAGE plpgsql AS \$\$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'Laboratory case teeth are retained' USING ERRCODE = '23514';
                    END IF;
                    -- Serialises with status changes of the case.
                    PERFORM 1 FROM laboratory_cases WHERE id = NEW.case_id AND clinic_id = NEW.clinic_id FOR UPDATE;
                    IF TG_OP = 'INSERT' THEN
                        IF {$badInsert} THEN
                            RAISE EXCEPTION 'Invalid laboratory case tooth' USING ERRCODE = '23514';
                        END IF;
                    ELSIF {$badUpdate} THEN
                        RAISE EXCEPTION 'Invalid laboratory case tooth change' USING ERRCODE = '23514';
                    END IF;
                    RETURN NEW;
                END;
                \$\$;
                CREATE TRIGGER laboratory_case_teeth_guard BEFORE INSERT OR UPDATE OR DELETE ON laboratory_case_teeth
                    FOR EACH ROW EXECUTE FUNCTION guard_laboratory_case_teeth();");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('laboratory_case_teeth') && DB::table('laboratory_case_teeth')->exists()) {
            throw new RuntimeException('Cannot drop retained laboratory case teeth.');
        }
        Schema::dropIfExists('laboratory_case_teeth');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS guard_laboratory_case_teeth()');
        }
    }
};
