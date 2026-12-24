<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table 110: the specialties of a dentist. The dentist must belong to the row's clinic. Removal sets deleted_at;
 * rows are never deleted and their keys never change.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $timestamp = $sqlite ? 'DATETIME' : 'TIMESTAMPTZ';

        DB::statement(<<<SQL
            CREATE TABLE dentist_specialties (
                dentist_id BIGINT NOT NULL,
                specialty_id BIGINT NOT NULL REFERENCES specialties (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                deleted_at {$timestamp} NULL,
                PRIMARY KEY (dentist_id, specialty_id),
                FOREIGN KEY (clinic_id, dentist_id) REFERENCES dentists (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement('CREATE INDEX dentist_specialties_clinic_idx ON dentist_specialties (clinic_id, dentist_id)');
        DB::statement('CREATE INDEX dentist_specialties_specialty_idx ON dentist_specialties (specialty_id)');

        if ($sqlite) {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER dentist_specialties_identity BEFORE UPDATE ON dentist_specialties
                WHEN NEW.dentist_id IS NOT OLD.dentist_id OR NEW.specialty_id IS NOT OLD.specialty_id OR NEW.clinic_id IS NOT OLD.clinic_id
                BEGIN
                    SELECT RAISE(ABORT, 'Dentist specialty keys are immutable');
                END
                SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER dentist_specialties_no_delete BEFORE DELETE ON dentist_specialties
                BEGIN
                    SELECT RAISE(ABORT, 'Dentist specialties are removed, not deleted');
                END
                SQL);

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION guard_dentist_specialties() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Dentist specialties are removed, not deleted' USING ERRCODE = '23514';
                END IF;
                IF NEW.dentist_id IS DISTINCT FROM OLD.dentist_id OR NEW.specialty_id IS DISTINCT FROM OLD.specialty_id
                    OR NEW.clinic_id IS DISTINCT FROM OLD.clinic_id THEN
                    RAISE EXCEPTION 'Dentist specialty keys are immutable' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER dentist_specialties_guard BEFORE UPDATE OR DELETE ON dentist_specialties
                FOR EACH ROW EXECUTE FUNCTION guard_dentist_specialties();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('dentist_specialties');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS guard_dentist_specialties()');
        }
    }
};
