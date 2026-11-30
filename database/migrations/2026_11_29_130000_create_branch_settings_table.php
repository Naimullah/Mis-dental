<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Canonical clinic-owned catalog. Future document modules should extend this table.
        Schema::create('document_templates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('clinic_id')->constrained()->restrictOnUpdate()->restrictOnDelete();
            $table->string('name', 180);
            $table->unique(['clinic_id', 'id']);
        });

        $sqlite = DB::getDriverName() === 'sqlite';
        $identity = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGSERIAL PRIMARY KEY';
        $integer = $sqlite ? "AND typeof(booking_buffer_minutes) = 'integer'" : '';
        $days = $sqlite ? "AND typeof(invoice_due_days) = 'integer'" : '';
        $booleans = $sqlite ? 'CHECK (online_booking_enabled IN (0, 1)), CHECK (room_conflict_checks IN (0, 1)),' : '';
        DB::statement(<<<SQL
            CREATE TABLE branch_settings (
                id {$identity},
                clinic_id BIGINT NOT NULL REFERENCES clinics(id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id BIGINT NOT NULL UNIQUE,
                booking_buffer_minutes INTEGER CHECK (booking_buffer_minutes IS NULL OR (booking_buffer_minutes BETWEEN 0 AND 120 {$integer})),
                online_booking_enabled BOOLEAN,
                room_conflict_checks BOOLEAN,
                local_calendar_code VARCHAR(32) CHECK (length(trim(local_calendar_code)) BETWEEN 1 AND 32),
                invoice_due_days INTEGER CHECK (invoice_due_days IS NULL OR (invoice_due_days BETWEEN 0 AND 2147483647 {$days})),
                print_template_id BIGINT,
                created_at TIMESTAMP,
                updated_at TIMESTAMP,
                {$booleans}
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, print_template_id) REFERENCES document_templates(clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        Schema::table('branch_settings', function (Blueprint $table): void {
            $table->index('clinic_id');
            $table->index(['clinic_id', 'print_template_id']);
        });

        if ($sqlite) {
            DB::unprepared("CREATE TRIGGER branch_settings_identity BEFORE UPDATE ON branch_settings
                WHEN OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.branch_id IS NOT NEW.branch_id
                BEGIN SELECT RAISE(ABORT, 'Branch settings identity is immutable'); END");

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION protect_branch_settings() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF (OLD.id, OLD.clinic_id, OLD.branch_id) IS DISTINCT FROM (NEW.id, NEW.clinic_id, NEW.branch_id) THEN
                    RAISE EXCEPTION 'Branch settings identity is immutable' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER branch_settings_identity BEFORE UPDATE ON branch_settings
                FOR EACH ROW EXECUTE FUNCTION protect_branch_settings();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_settings');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS protect_branch_settings()');
        }
        Schema::dropIfExists('document_templates');
    }
};
