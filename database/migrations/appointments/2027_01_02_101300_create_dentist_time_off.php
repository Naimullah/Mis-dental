<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        $stamp = $sqlite ? 'DATETIME' : 'TIMESTAMPTZ';
        DB::statement("CREATE TABLE dentist_time_off (
            id $id, clinic_id BIGINT NOT NULL, branch_id BIGINT NOT NULL, dentist_id BIGINT NOT NULL,
            starts_at $stamp NOT NULL, ends_at $stamp NOT NULL, reason VARCHAR(500),
            approval_status VARCHAR(20) NOT NULL DEFAULT 'pending' CHECK (approval_status IN ('pending','approved','cancelled')),
            created_by BIGINT NOT NULL REFERENCES users(id), approved_by BIGINT REFERENCES users(id),
            CHECK (starts_at < ends_at),
            CHECK (approval_status='cancelled' OR (approval_status='approved')=(approved_by IS NOT NULL)),
            FOREIGN KEY (clinic_id,branch_id) REFERENCES clinic_branches(clinic_id,id),
            FOREIGN KEY (clinic_id,dentist_id) REFERENCES dentists(clinic_id,id)
        )");
        DB::statement('CREATE INDEX dentist_time_off_slots ON dentist_time_off(clinic_id,branch_id,dentist_id,approval_status,starts_at,ends_at)');
        if ($sqlite) {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER dentist_leave_valid BEFORE INSERT ON dentist_time_off
                WHEN strftime('%Y-%m-%d %H:%M:%S',NEW.starts_at,'+0 days') IS NOT NEW.starts_at
                  OR strftime('%Y-%m-%d %H:%M:%S',NEW.ends_at,'+0 days') IS NOT NEW.ends_at
                BEGIN SELECT RAISE(ABORT,'Invalid leave date'); END;
                CREATE TRIGGER dentist_leave_status BEFORE UPDATE ON dentist_time_off
                WHEN OLD.approval_status='cancelled' OR NEW.approval_status='pending'
                  OR OLD.approval_status=NEW.approval_status OR OLD.id<>NEW.id OR OLD.clinic_id<>NEW.clinic_id
                  OR OLD.branch_id<>NEW.branch_id OR OLD.dentist_id<>NEW.dentist_id OR OLD.starts_at<>NEW.starts_at
                  OR OLD.ends_at<>NEW.ends_at OR OLD.created_by<>NEW.created_by OR OLD.reason IS NOT NEW.reason
                  OR (NEW.approval_status='cancelled' AND OLD.approved_by IS NOT NEW.approved_by)
                BEGIN SELECT RAISE(ABORT,'Invalid leave transition'); END;
                CREATE TRIGGER dentist_leave_retain BEFORE DELETE ON dentist_time_off
                BEGIN SELECT RAISE(ABORT,'Cancel leave instead'); END;
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::table('dentist_time_off')->exists()) {
            throw new LogicException('Preserve recorded time off.');
        }
        Schema::dropIfExists('dentist_time_off');
    }
};
