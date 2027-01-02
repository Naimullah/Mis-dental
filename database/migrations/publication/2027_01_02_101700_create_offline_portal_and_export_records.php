<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['report_export_jobs', 'online_booking_public_tokens', 'patient_portal_accounts',
        'portal_identities', 'offline_mutations', 'offline_devices'];

    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        DB::statement("CREATE TABLE offline_devices (
            id $id, clinic_id BIGINT NOT NULL, branch_id BIGINT NOT NULL, registered_user_id BIGINT NOT NULL REFERENCES users(id),
            device_public_key TEXT NOT NULL UNIQUE, device_label VARCHAR(180) NOT NULL, last_seen_at TIMESTAMPTZ NOT NULL,
            status VARCHAR(40) NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','active','revoked')), revoked_at TIMESTAMPTZ,
            CHECK ((status='revoked')=(revoked_at IS NOT NULL)), UNIQUE(clinic_id,branch_id,id,registered_user_id),
            FOREIGN KEY(clinic_id,branch_id) REFERENCES clinic_branches(clinic_id,id)
        )");
        DB::statement("CREATE TABLE offline_mutations (
            id $id, clinic_id BIGINT NOT NULL, branch_id BIGINT NOT NULL, device_id BIGINT NOT NULL, actor_user_id BIGINT NOT NULL,
            client_mutation_uuid UUID NOT NULL, entity_type VARCHAR(40) NOT NULL, operation VARCHAR(40) NOT NULL,
            encrypted_payload TEXT NOT NULL, base_row_version BIGINT NOT NULL CHECK(base_row_version>=0),
            status VARCHAR(40) NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','applied','conflict','rejected')),
            received_at TIMESTAMPTZ NOT NULL, processed_at TIMESTAMPTZ,
            CHECK ((status='pending')=(processed_at IS NULL)), CHECK(processed_at>=received_at),
            UNIQUE(clinic_id,device_id,client_mutation_uuid),
            FOREIGN KEY(clinic_id,branch_id,device_id,actor_user_id) REFERENCES offline_devices(clinic_id,branch_id,id,registered_user_id)
        )");
        DB::statement('CREATE INDEX offline_queue ON offline_mutations(clinic_id,branch_id,status,received_at)');

        // Store the full password hash produced by the configured Laravel hasher.
        DB::statement("CREATE TABLE portal_identities (
            id $id, email VARCHAR(254), phone_e164 VARCHAR(16) UNIQUE,
            password_hash VARCHAR(255) NOT NULL, mfa_enabled BOOLEAN NOT NULL DEFAULT FALSE,
            status VARCHAR(40) NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','active','disabled')),
            created_at TIMESTAMPTZ NOT NULL, preferred_locale_code VARCHAR(20) REFERENCES locales(code),
            preferred_calendar_code VARCHAR(32), CHECK(coalesce(length(trim(email)),0)>0 OR coalesce(length(trim(phone_e164)),0)>0)
        )");
        DB::statement('CREATE UNIQUE INDEX portal_email ON portal_identities(lower(trim(email))) WHERE email IS NOT NULL');
        DB::statement("CREATE TABLE patient_portal_accounts (
            id $id, clinic_id BIGINT NOT NULL, patient_id BIGINT NOT NULL,
            portal_identity_id BIGINT NOT NULL REFERENCES portal_identities(id),
            status VARCHAR(40) NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','active','revoked')),
            created_at TIMESTAMPTZ NOT NULL, UNIQUE(clinic_id,patient_id,portal_identity_id),
            FOREIGN KEY(clinic_id,patient_id) REFERENCES patients(clinic_id,id)
        )");
        DB::statement('CREATE INDEX portal_access ON patient_portal_accounts(portal_identity_id,status,clinic_id)');
        DB::statement("CREATE TABLE online_booking_public_tokens (
            id $id, clinic_id BIGINT NOT NULL, branch_id BIGINT NOT NULL, appointment_id BIGINT NOT NULL,
            token_hash CHAR(64) NOT NULL UNIQUE CHECK(length(token_hash)=64), purpose VARCHAR(40) NOT NULL,
            expires_at TIMESTAMPTZ NOT NULL, used_at TIMESTAMPTZ, CHECK(used_at<expires_at),
            FOREIGN KEY(clinic_id,branch_id,appointment_id) REFERENCES appointments(clinic_id,branch_id,id)
        )");
        DB::statement("CREATE TABLE report_export_jobs (
            id $id, clinic_id BIGINT NOT NULL REFERENCES clinics(id), branch_id BIGINT,
            user_id BIGINT NOT NULL REFERENCES users(id), report_code VARCHAR(40) NOT NULL,
            filter_hash CHAR(64) NOT NULL CHECK(length(filter_hash)=64), format VARCHAR(40) NOT NULL,
            storage_key VARCHAR(500) UNIQUE, expires_at TIMESTAMPTZ,
            status VARCHAR(40) NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','running','ready','failed','revoked','expired')),
            created_at TIMESTAMPTZ NOT NULL, locale_code VARCHAR(20) REFERENCES locales(code),
            time_zone VARCHAR(64), calendar_code VARCHAR(32), numbering_system_code VARCHAR(32),
            CHECK(status<>'ready' OR (storage_key IS NOT NULL AND expires_at IS NOT NULL AND expires_at>created_at)),
            FOREIGN KEY(clinic_id,branch_id) REFERENCES clinic_branches(clinic_id,id)
        )");
        DB::statement('CREATE INDEX export_owner ON report_export_jobs(clinic_id,user_id,branch_id,status,expires_at)');

        if ($sqlite) {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER offline_origin BEFORE INSERT ON offline_mutations
                WHEN NEW.status<>'pending' OR NOT EXISTS (SELECT 1 FROM offline_devices d WHERE d.id=NEW.device_id AND d.status='active')
                BEGIN SELECT RAISE(ABORT,'Inactive device or invalid mutation state'); END;
                CREATE TRIGGER offline_terminal BEFORE UPDATE ON offline_mutations
                WHEN OLD.status<>'pending' OR NEW.status='pending' OR NEW.id<>OLD.id OR NEW.clinic_id<>OLD.clinic_id
                  OR NEW.branch_id<>OLD.branch_id OR NEW.device_id<>OLD.device_id OR NEW.actor_user_id<>OLD.actor_user_id
                  OR NEW.client_mutation_uuid<>OLD.client_mutation_uuid OR NEW.operation<>OLD.operation OR NEW.entity_type<>OLD.entity_type
                  OR NEW.base_row_version<>OLD.base_row_version OR NEW.encrypted_payload<>OLD.encrypted_payload OR NEW.received_at<>OLD.received_at
                  OR (NEW.status='applied' AND NOT EXISTS (SELECT 1 FROM offline_devices d WHERE d.id=NEW.device_id AND d.status='active'))
                BEGIN SELECT RAISE(ABORT,'Invalid mutation transition'); END;
                CREATE TRIGGER offline_revoked BEFORE UPDATE ON offline_devices WHEN OLD.status='revoked'
                BEGIN SELECT RAISE(ABORT,'Revoked device'); END;
                CREATE TRIGGER booking_token_once BEFORE UPDATE ON online_booking_public_tokens
                WHEN OLD.used_at IS NOT NULL OR NEW.used_at IS NULL OR NEW.id<>OLD.id OR NEW.token_hash<>OLD.token_hash
                  OR NEW.clinic_id<>OLD.clinic_id OR NEW.branch_id<>OLD.branch_id OR NEW.appointment_id<>OLD.appointment_id
                  OR NEW.expires_at<>OLD.expires_at OR NEW.purpose<>OLD.purpose
                BEGIN SELECT RAISE(ABORT,'Invalid booking token transition'); END;
                SQL);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (DB::table($table)->exists()) {
                throw new LogicException('Preserve identity and access records.');
            }
        }
        foreach (self::TABLES as $table) {
            Schema::drop($table);
        }
    }
};
