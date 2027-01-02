<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Table 29: the database keeps what BranchService already promises. A branch keeps its id, clinic and
 * code for life, and its status only follows draft -> active <-> suspended -> closed (closed is final;
 * draft can also close). The trigger does not depend on the order of other branch triggers and does
 * not touch any row, so existing data needs no rewriting. The PostgreSQL branch has never been run.
 */
return new class extends Migration
{
    private const MOVED = 'OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id OR OLD.code <> NEW.code';

    private const BAD_STATUS = "OLD.status <> NEW.status AND NOT (
        (OLD.status = 'draft' AND NEW.status IN ('active', 'closed'))
        OR (OLD.status = 'active' AND NEW.status IN ('suspended', 'closed'))
        OR (OLD.status = 'suspended' AND NEW.status IN ('active', 'closed'))
    )";

    public function up(): void
    {
        $moved = self::MOVED;
        $badStatus = self::BAD_STATUS;

        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER clinic_branches_identity BEFORE UPDATE ON clinic_branches WHEN {$moved}
                BEGIN SELECT RAISE(ABORT, 'A branch keeps its id, clinic and code'); END");
            DB::unprepared("CREATE TRIGGER clinic_branches_lifecycle BEFORE UPDATE ON clinic_branches WHEN {$badStatus}
                BEGIN SELECT RAISE(ABORT, 'That branch status change is not allowed'); END");

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_clinic_branches() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF {$moved} THEN
                    RAISE EXCEPTION 'A branch keeps its id, clinic and code' USING ERRCODE = '23514';
                END IF;
                IF {$badStatus} THEN
                    RAISE EXCEPTION 'That branch status change is not allowed' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER clinic_branches_guard BEFORE UPDATE ON clinic_branches
                FOR EACH ROW EXECUTE FUNCTION guard_clinic_branches();
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS clinic_branches_identity');
            DB::unprepared('DROP TRIGGER IF EXISTS clinic_branches_lifecycle');

            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS clinic_branches_guard ON clinic_branches;
            DROP FUNCTION IF EXISTS guard_clinic_branches();');
    }
};
