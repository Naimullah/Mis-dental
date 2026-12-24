<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $invalid = DB::table('branch_addresses')
            ->whereNull('administrative_area_id')
            ->orWhereNull('street_address')
            ->orWhereRaw('length(trim(street_address)) = 0')
            ->count();
        if ($invalid > 0) {
            throw new RuntimeException("Branch address contract migration requires a verified area and street for every existing row ({$invalid} rows need review).");
        }

        if (DB::getDriverName() === 'sqlite') {
            $this->rebuildSqliteTable();

            return;
        }

        $this->alterPostgresTable();
    }

    private function rebuildSqliteTable(): void
    {
        $triggerRows = DB::select("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND sql IS NOT NULL AND (tbl_name = 'branch_addresses' OR (tbl_name IN ('clinic_branches', 'administrative_areas') AND sql LIKE '%branch_addresses%'))");
        foreach ($triggerRows as $trigger) {
            $name = str_replace('"', '""', $trigger->name);
            DB::statement("DROP TRIGGER IF EXISTS \"{$name}\"");
        }

        $deleted = Schema::hasColumn('branch_addresses', 'deleted_at') ? 'deleted_at' : 'NULL';
        DB::statement(<<<'SQL'
            CREATE TABLE branch_addresses_contract_new (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                branch_id BIGINT NOT NULL,
                administrative_area_id BIGINT NOT NULL REFERENCES administrative_areas (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                address_type VARCHAR(40) NOT NULL,
                city_or_locality VARCHAR(160) NOT NULL,
                district_or_neighborhood VARCHAR(160) NULL,
                street_address TEXT NOT NULL,
                building_name VARCHAR(180) NULL,
                postal_code VARCHAR(40) NULL,
                landmark VARCHAR(160) NULL,
                directions TEXT NULL,
                latitude DECIMAL(9,6) NULL,
                longitude DECIMAL(9,6) NULL,
                is_primary BOOLEAN NOT NULL DEFAULT FALSE,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                deleted_at DATETIME NULL,
                CONSTRAINT branch_addresses_branch_clinic_fk FOREIGN KEY (clinic_id, branch_id)
                    REFERENCES clinic_branches (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                CONSTRAINT branch_addresses_type_check CHECK (address_type IN ('operating', 'entrance', 'delivery')),
                CONSTRAINT branch_addresses_city_check CHECK (length(trim(city_or_locality)) BETWEEN 1 AND 160),
                CONSTRAINT branch_addresses_district_check CHECK (district_or_neighborhood IS NULL OR length(trim(district_or_neighborhood)) BETWEEN 1 AND 160),
                CONSTRAINT branch_addresses_street_check CHECK (length(trim(street_address)) > 0),
                CONSTRAINT branch_addresses_building_check CHECK (building_name IS NULL OR length(trim(building_name)) BETWEEN 1 AND 180),
                CONSTRAINT branch_addresses_postal_check CHECK (postal_code IS NULL OR length(trim(postal_code)) BETWEEN 1 AND 40),
                CONSTRAINT branch_addresses_landmark_check CHECK (landmark IS NULL OR length(trim(landmark)) BETWEEN 1 AND 160),
                CONSTRAINT branch_addresses_directions_check CHECK (directions IS NULL OR length(trim(directions)) > 0),
                CONSTRAINT branch_addresses_location_check CHECK (length(trim(street_address)) > 0),
                CONSTRAINT branch_addresses_coordinates_pair CHECK ((latitude IS NULL) = (longitude IS NULL)),
                CONSTRAINT branch_addresses_latitude_check CHECK (latitude IS NULL OR latitude BETWEEN -90 AND 90),
                CONSTRAINT branch_addresses_longitude_check CHECK (longitude IS NULL OR longitude BETWEEN -180 AND 180),
                CONSTRAINT branch_addresses_primary_check CHECK (is_primary IN (0, 1))
            )
            SQL);

        DB::statement("INSERT INTO branch_addresses_contract_new (id, clinic_id, branch_id, administrative_area_id, address_type, city_or_locality, district_or_neighborhood, street_address, building_name, postal_code, landmark, directions, latitude, longitude, is_primary, created_at, updated_at, deleted_at) SELECT id, clinic_id, branch_id, administrative_area_id, address_type, city_or_locality, district_or_neighborhood, street_address, building_name, postal_code, landmark, directions, latitude, longitude, is_primary, created_at, updated_at, {$deleted} FROM branch_addresses");
        Schema::drop('branch_addresses');
        Schema::rename('branch_addresses_contract_new', 'branch_addresses');

        DB::statement('CREATE INDEX branch_addresses_clinic_branch_idx ON branch_addresses (clinic_id, branch_id)');
        DB::statement('CREATE INDEX branch_addresses_clinic_branch_area_idx ON branch_addresses (clinic_id, branch_id, administrative_area_id)');
        DB::statement('CREATE INDEX branch_addresses_area_idx ON branch_addresses (administrative_area_id)');
        DB::statement('CREATE INDEX branch_addresses_branch_type_idx ON branch_addresses (branch_id, address_type)');
        DB::statement('CREATE UNIQUE INDEX branch_addresses_primary_unique ON branch_addresses (branch_id) WHERE is_primary = TRUE AND deleted_at IS NULL');

        foreach ($triggerRows as $trigger) {
            DB::unprepared($trigger->sql);
        }
    }

    private function alterPostgresTable(): void
    {
        DB::statement('ALTER TABLE branch_addresses ADD COLUMN deleted_at TIMESTAMPTZ NULL');
        DB::statement('ALTER TABLE branch_addresses ALTER COLUMN administrative_area_id SET NOT NULL');
        DB::statement('ALTER TABLE branch_addresses ALTER COLUMN address_type TYPE VARCHAR(40)');
        DB::statement('ALTER TABLE branch_addresses ALTER COLUMN street_address TYPE TEXT');
        DB::statement('ALTER TABLE branch_addresses ALTER COLUMN street_address SET NOT NULL');
        DB::statement('ALTER TABLE branch_addresses ALTER COLUMN building_name TYPE VARCHAR(180)');
        DB::statement('ALTER TABLE branch_addresses ALTER COLUMN postal_code TYPE VARCHAR(40)');
        DB::statement("ALTER TABLE branch_addresses ALTER COLUMN created_at TYPE TIMESTAMPTZ USING created_at AT TIME ZONE 'UTC'");
        DB::statement("ALTER TABLE branch_addresses ALTER COLUMN updated_at TYPE TIMESTAMPTZ USING updated_at AT TIME ZONE 'UTC'");

        DB::statement('ALTER TABLE branch_addresses DROP CONSTRAINT branch_addresses_street_check');
        DB::statement('ALTER TABLE branch_addresses DROP CONSTRAINT branch_addresses_building_check');
        DB::statement('ALTER TABLE branch_addresses DROP CONSTRAINT branch_addresses_postal_check');
        DB::statement('ALTER TABLE branch_addresses ADD CONSTRAINT branch_addresses_street_check CHECK (length(trim(street_address)) > 0)');
        DB::statement('ALTER TABLE branch_addresses ADD CONSTRAINT branch_addresses_building_check CHECK (building_name IS NULL OR length(trim(building_name)) BETWEEN 1 AND 180)');
        DB::statement('ALTER TABLE branch_addresses ADD CONSTRAINT branch_addresses_postal_check CHECK (postal_code IS NULL OR length(trim(postal_code)) BETWEEN 1 AND 40)');

        DB::statement('DROP INDEX branch_addresses_primary_unique');
        DB::statement('CREATE INDEX branch_addresses_clinic_branch_area_idx ON branch_addresses (clinic_id, branch_id, administrative_area_id)');
        DB::statement('CREATE UNIQUE INDEX branch_addresses_primary_unique ON branch_addresses (branch_id) WHERE is_primary AND deleted_at IS NULL');
    }

    public function down(): void
    {
        throw new RuntimeException('Branch address contract migration is forward-only; use a reviewed recovery migration.');
    }
};
