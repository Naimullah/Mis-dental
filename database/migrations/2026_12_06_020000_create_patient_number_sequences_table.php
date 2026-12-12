<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'pgsql'], true)) {
            throw new RuntimeException('Patient numbering requires SQLite or PostgreSQL.');
        }

        if (DB::table('patients')->exists()) {
            throw new RuntimeException('Existing patients require an approved numbering initialization.');
        }

        $integer = $driver === 'sqlite' ? "AND typeof(last_value) = 'integer'" : '';
        DB::statement("CREATE TABLE patient_number_sequences (
            clinic_id BIGINT NOT NULL PRIMARY KEY REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
            last_value BIGINT NOT NULL CHECK (last_value > 0 {$integer})
        )");

        if ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER patient_sequences_no_replace BEFORE INSERT ON patient_number_sequences
                WHEN EXISTS (SELECT 1 FROM patient_number_sequences WHERE clinic_id = NEW.clinic_id)
                BEGIN SELECT RAISE(ABORT, 'Patient number counters cannot be replaced'); END;
                CREATE TRIGGER patient_sequences_increment_only BEFORE UPDATE ON patient_number_sequences
                WHEN NEW.clinic_id <> OLD.clinic_id OR NEW.last_value <> OLD.last_value + 1
                BEGIN SELECT RAISE(ABORT, 'Patient number counters must advance by one'); END;
                CREATE TRIGGER patient_sequences_no_delete BEFORE DELETE ON patient_number_sequences
                BEGIN SELECT RAISE(ABORT, 'Patient number counters are retained'); END;
                SQL);

            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION protect_patient_sequences() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP <> 'UPDATE' THEN
                    RAISE EXCEPTION 'Patient number counters are retained';
                END IF;
                IF NEW.clinic_id <> OLD.clinic_id OR NEW.last_value <> OLD.last_value + 1 THEN
                    RAISE EXCEPTION 'Patient number counters must advance by one';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER patient_sequences_guard BEFORE UPDATE OR DELETE ON patient_number_sequences
                FOR EACH ROW EXECUTE FUNCTION protect_patient_sequences();
            CREATE TRIGGER patient_sequences_no_truncate BEFORE TRUNCATE ON patient_number_sequences
                FOR EACH STATEMENT EXECUTE FUNCTION protect_patient_sequences();
            SQL);
    }

    public function down(): void
    {
        if (DB::table('patient_number_sequences')->exists()) {
            throw new RuntimeException('Cannot drop allocated patient number counters.');
        }
        Schema::dropIfExists('patient_number_sequences');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION protect_patient_sequences()');
        }
    }
};
