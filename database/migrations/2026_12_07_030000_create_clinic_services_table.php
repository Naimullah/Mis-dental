<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table 45: the services one clinic offers. The clinic and code never change and a row is never deleted.
 * UNIQUE (clinic_id, id) lets child tables reference a service together with its clinic.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $identity = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        $wholeMinutes = $sqlite ? "typeof(default_duration_minutes) = 'integer' AND " : '';

        DB::statement(<<<SQL
            CREATE TABLE clinic_services (
                id {$identity},
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                service_id BIGINT NULL REFERENCES services (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                code VARCHAR(50) NOT NULL CHECK (length(trim(code)) > 0 AND length(code) <= 50),
                display_name VARCHAR(180) NOT NULL CHECK (length(trim(display_name)) > 0 AND length(display_name) <= 180),
                default_duration_minutes SMALLINT NULL CHECK (default_duration_minutes IS NULL OR ({$wholeMinutes}default_duration_minutes BETWEEN 1 AND 1440)),
                is_active BOOLEAN NOT NULL DEFAULT TRUE,
                UNIQUE (clinic_id, id)
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX clinic_services_clinic_code_unique ON clinic_services (clinic_id, lower(code))');
        DB::statement('CREATE INDEX clinic_services_service_idx ON clinic_services (service_id)');

        $moved = 'OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id OR OLD.code <> NEW.code';
        if ($sqlite) {
            DB::unprepared("CREATE TRIGGER clinic_services_identity BEFORE UPDATE ON clinic_services WHEN {$moved}
                BEGIN SELECT RAISE(ABORT, 'A clinic service keeps its clinic and code'); END");
            DB::unprepared("CREATE TRIGGER clinic_services_keep BEFORE DELETE ON clinic_services
                BEGIN SELECT RAISE(ABORT, 'Clinic services are deactivated, not deleted'); END");

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_clinic_services() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Clinic services are deactivated, not deleted' USING ERRCODE = '23514'; END IF;
                IF {$moved} THEN RAISE EXCEPTION 'A clinic service keeps its clinic and code' USING ERRCODE = '23514'; END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER clinic_services_guard BEFORE UPDATE OR DELETE ON clinic_services
                FOR EACH ROW EXECUTE FUNCTION guard_clinic_services();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_services');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION guard_clinic_services()');
        }
    }
};
