<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table 111: which of a clinic's services a dentist performs. The dentist and the service belong to the row's
 * clinic. is_active is the logical removal; rows are never deleted and their keys never change.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';

        DB::statement(<<<'SQL'
            CREATE TABLE dentist_service_competencies (
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                dentist_id BIGINT NOT NULL,
                clinic_service_id BIGINT NOT NULL,
                is_active BOOLEAN NOT NULL CHECK (is_active IN (FALSE, TRUE)),
                PRIMARY KEY (dentist_id, clinic_service_id),
                FOREIGN KEY (clinic_id, dentist_id) REFERENCES dentists (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                FOREIGN KEY (clinic_id, clinic_service_id) REFERENCES clinic_services (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX dentist_competencies_clinic_idx ON dentist_service_competencies (clinic_id, dentist_id)');
        DB::statement('CREATE INDEX dentist_competencies_service_idx ON dentist_service_competencies (clinic_id, clinic_service_id)');

        if ($sqlite) {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER dentist_competencies_identity BEFORE UPDATE ON dentist_service_competencies
                WHEN NEW.clinic_id IS NOT OLD.clinic_id OR NEW.dentist_id IS NOT OLD.dentist_id OR NEW.clinic_service_id IS NOT OLD.clinic_service_id
                BEGIN
                    SELECT RAISE(ABORT, 'Competency keys are immutable');
                END
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER dentist_competencies_no_delete BEFORE DELETE ON dentist_service_competencies
                BEGIN
                    SELECT RAISE(ABORT, 'Competencies are deactivated, not deleted');
                END
                SQL);

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION guard_dentist_competencies() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Competencies are deactivated, not deleted' USING ERRCODE = '23514';
                END IF;
                IF NEW.clinic_id IS DISTINCT FROM OLD.clinic_id OR NEW.dentist_id IS DISTINCT FROM OLD.dentist_id
                    OR NEW.clinic_service_id IS DISTINCT FROM OLD.clinic_service_id THEN
                    RAISE EXCEPTION 'Competency keys are immutable' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER dentist_competencies_guard BEFORE UPDATE OR DELETE ON dentist_service_competencies
                FOR EACH ROW EXECUTE FUNCTION guard_dentist_competencies();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('dentist_service_competencies');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS guard_dentist_competencies()');
        }
    }
};
