<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('branch_licenses', 'deleted_at')) {
            return;
        }

        if (DB::table('branch_licenses')->whereRaw('length(license_number) > 40')->exists()) {
            throw new RuntimeException('Branch license numbers over 40 characters must be resolved before this migration.');
        }

        DB::table('branch_licenses')->whereNull('document_storage_key')->orderBy('id')->eachById(
            fn (object $row) => DB::table('branch_licenses')->where('id', $row->id)
                ->update(['document_storage_key' => 'branch-licenses/legacy/'.$row->id.'/'.Str::uuid()]),
        );

        if (DB::getDriverName() === 'sqlite') {
            $this->upgradeSqlite();

            return;
        }

        DB::statement('ALTER TABLE branch_licenses ADD COLUMN deleted_at TIMESTAMPTZ NULL');
        DB::statement('ALTER TABLE branch_licenses DROP CONSTRAINT IF EXISTS branch_licenses_license_type_id_issuing_authority_license_number_unique');
        DB::statement('ALTER TABLE branch_licenses DROP CONSTRAINT IF EXISTS branch_licenses_license_type_id_issuing_authority_license_number_key');
        DB::statement('ALTER TABLE branch_licenses DROP CONSTRAINT IF EXISTS branch_licenses_document_storage_key_check');
        DB::statement('ALTER TABLE branch_licenses DROP CONSTRAINT IF EXISTS branch_licenses_license_number_check');
        DB::statement('ALTER TABLE branch_licenses DROP CONSTRAINT IF EXISTS branch_licenses_verification_status_check');
        DB::statement('ALTER TABLE branch_licenses ALTER COLUMN license_number TYPE VARCHAR(40)');
        DB::statement('ALTER TABLE branch_licenses ALTER COLUMN verification_status TYPE VARCHAR(40)');
        DB::statement('ALTER TABLE branch_licenses ALTER COLUMN document_storage_key TYPE VARCHAR(500)');
        DB::statement('ALTER TABLE branch_licenses ALTER COLUMN document_storage_key SET NOT NULL');
        DB::statement("ALTER TABLE branch_licenses ALTER COLUMN created_at TYPE TIMESTAMPTZ USING created_at AT TIME ZONE 'UTC'");
        DB::statement('ALTER TABLE branch_licenses ADD CONSTRAINT branch_licenses_license_number_check CHECK (length(trim(license_number)) > 0 AND length(license_number) <= 40)');
        DB::statement('ALTER TABLE branch_licenses ADD CONSTRAINT branch_licenses_verification_status_check CHECK (verification_status IN (\'pending\', \'verified\', \'rejected\'))');
        DB::statement('ALTER TABLE branch_licenses ADD CONSTRAINT branch_licenses_document_storage_key_check CHECK (length(trim(document_storage_key)) > 0 AND length(document_storage_key) <= 500)');
        DB::statement('DROP INDEX IF EXISTS branch_licenses_owner_idx');
        DB::statement('CREATE INDEX branch_licenses_owner_idx ON branch_licenses (clinic_id, branch_id, license_type_id)');
        DB::statement('CREATE UNIQUE INDEX branch_licenses_active_identity_unique ON branch_licenses (license_type_id, issuing_authority, license_number) WHERE deleted_at IS NULL');
    }

    public function down(): void
    {
        throw new RuntimeException('The branch license contract migration is forward-only.');
    }

    private function upgradeSqlite(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS branch_licenses_validate_insert');
        DB::unprepared('DROP TRIGGER IF EXISTS branch_licenses_guard_update');
        DB::unprepared('DROP TRIGGER IF EXISTS branch_licenses_guard_delete');
        DB::unprepared('DROP TRIGGER IF EXISTS branch_licenses_guard_country');
        DB::statement(<<<'SQL'
            CREATE TABLE branch_licenses_next (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id BIGINT NOT NULL,
                license_type_id BIGINT NOT NULL REFERENCES license_types (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                license_number VARCHAR(40) NOT NULL CHECK (length(trim(license_number)) > 0 AND length(license_number) <= 40),
                issuing_authority VARCHAR(160) NOT NULL CHECK (length(trim(issuing_authority)) > 0 AND length(issuing_authority) <= 160),
                issued_on DATE NOT NULL,
                expires_on DATE NULL,
                verification_status VARCHAR(40) NOT NULL DEFAULT 'pending' CHECK (verification_status IN ('pending', 'verified', 'rejected')),
                document_storage_key VARCHAR(500) NOT NULL CHECK (length(trim(document_storage_key)) > 0 AND length(document_storage_key) <= 500),
                created_at DATETIME NOT NULL,
                deleted_at DATETIME NULL,
                CHECK (date(issued_on, '+0 days') IS issued_on AND date(expires_on, '+0 days') IS expires_on),
                CHECK (expires_on IS NULL OR expires_on >= issued_on),
                FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT
            )
            SQL);
        DB::statement(<<<'SQL'
            INSERT INTO branch_licenses_next
                (id, clinic_id, branch_id, license_type_id, license_number, issuing_authority, issued_on,
                 expires_on, verification_status, document_storage_key, created_at)
            SELECT id, clinic_id, branch_id, license_type_id, license_number, issuing_authority, issued_on,
                   expires_on, verification_status, document_storage_key, created_at
            FROM branch_licenses
            SQL);
        DB::statement('DROP TABLE branch_licenses');
        DB::statement('ALTER TABLE branch_licenses_next RENAME TO branch_licenses');
        DB::statement('CREATE INDEX branch_licenses_owner_idx ON branch_licenses (clinic_id, branch_id, license_type_id)');
        DB::statement('CREATE UNIQUE INDEX branch_licenses_active_identity_unique ON branch_licenses (license_type_id, issuing_authority, license_number) WHERE deleted_at IS NULL');
        DB::unprepared("CREATE TRIGGER branch_licenses_validate_insert BEFORE INSERT ON branch_licenses WHEN NEW.verification_status <> 'pending' OR NOT EXISTS (SELECT 1 FROM clinic_branches b JOIN license_types t ON t.id = NEW.license_type_id WHERE b.id = NEW.branch_id AND b.clinic_id = NEW.clinic_id AND t.country_code = b.country_iso2 AND t.applies_to = 'facility' AND t.is_active = TRUE) BEGIN SELECT RAISE(ABORT, 'Invalid branch facility license'); END");
        DB::unprepared("CREATE TRIGGER branch_licenses_guard_update BEFORE UPDATE ON branch_licenses WHEN OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id OR OLD.branch_id IS NOT NEW.branch_id OR OLD.license_type_id IS NOT NEW.license_type_id OR OLD.document_storage_key IS NOT NEW.document_storage_key OR OLD.created_at IS NOT NEW.created_at OR (OLD.verification_status <> 'pending' AND ((OLD.license_number IS NOT NEW.license_number OR OLD.issuing_authority IS NOT NEW.issuing_authority OR OLD.issued_on IS NOT NEW.issued_on OR OLD.expires_on IS NOT NEW.expires_on) OR OLD.verification_status IS NOT NEW.verification_status)) OR (OLD.verification_status IS NOT NEW.verification_status AND (OLD.license_number IS NOT NEW.license_number OR OLD.issuing_authority IS NOT NEW.issuing_authority OR OLD.issued_on IS NOT NEW.issued_on OR OLD.expires_on IS NOT NEW.expires_on)) BEGIN SELECT RAISE(ABORT, 'Invalid branch license change'); END");
        DB::unprepared("CREATE TRIGGER branch_licenses_guard_delete BEFORE DELETE ON branch_licenses BEGIN SELECT RAISE(ABORT, 'Branch licenses must be soft deleted'); END");
        DB::unprepared("CREATE TRIGGER branch_licenses_guard_country BEFORE UPDATE OF country_iso2 ON clinic_branches WHEN OLD.country_iso2 IS NOT NEW.country_iso2 AND EXISTS (SELECT 1 FROM branch_licenses WHERE branch_id = OLD.id AND clinic_id = OLD.clinic_id) BEGIN SELECT RAISE(ABORT, 'Branch country cannot change while licenses exist'); END");
    }
};
