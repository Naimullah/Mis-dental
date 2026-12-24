<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Records a user can remove are marked with deleted_at instead of being erased: translations,
 * clinic and branch contacts, prices that have not started, and custom permissions.
 * A removed row never blocks a new one: contact uniqueness and price overlap ignore it.
 */
return new class extends Migration
{
    private const TABLES = [
        'administrative_area_translations', 'announcement_translations', 'branch_translations',
        'clinic_service_translations', 'clinic_translations', 'country_translations', 'currency_translations',
        'department_translations', 'identity_document_type_translations', 'license_type_translations',
        'permission_translations', 'position_translations', 'role_translations', 'service_category_translations',
        'service_translations', 'subscription_plan_translations', 'tax_code_translations',
        'tooth_numbering_system_translations', 'tooth_translations',
        'clinic_service_prices', 'subscription_plan_prices', 'permissions',
    ];

    private const PRICES = [
        'clinic_service_prices' => [
            'lock' => "'clinic-service-price:' || NEW.clinic_service_id",
            'function' => 'guard_clinic_service_prices',
            'moved' => 'OLD.id <> NEW.id OR OLD.clinic_id <> NEW.clinic_id OR OLD.clinic_service_id <> NEW.clinic_service_id',
            'movedMessage' => 'A price cannot move to another service.',
            'terms' => ['currency_code', 'unit_price', 'effective_from', 'is_active'],
            'frozen' => 'NOT OLD.is_active OR ',
            'same' => ['clinic_service_id', 'currency_code'],
            'active' => true,
        ],
        'subscription_plan_prices' => [
            'lock' => "'plan-price:' || NEW.plan_id",
            'function' => 'guard_subscription_plan_prices',
            'moved' => 'OLD.id <> NEW.id OR OLD.plan_id <> NEW.plan_id',
            'movedMessage' => 'A price cannot move to another plan.',
            'terms' => ['country_code', 'currency_code', 'billing_period_months', 'amount', 'effective_from'],
            'frozen' => '',
            'same' => ['plan_id', 'country_code', 'currency_code', 'billing_period_months'],
            'active' => false,
        ],
    ];

    public function up(): void
    {
        $type = $this->sqlite() ? 'DATETIME' : 'TIMESTAMP';
        foreach (self::TABLES as $table) {
            DB::statement("ALTER TABLE {$table} ADD COLUMN deleted_at {$type} NULL");
        }

        $this->contacts(removable: true);
        foreach (array_keys(self::PRICES) as $table) {
            $this->priceGuards($table, removable: true);
        }
        $this->permissionGuards();
    }

    public function down(): void
    {
        foreach ([...self::TABLES, 'clinic_contacts', 'branch_contacts'] as $table) {
            if (DB::table($table)->whereNotNull('deleted_at')->exists()) {
                throw new RuntimeException("{$table} holds removed records; rolling back would bring them back.");
            }
        }

        $this->dropPermissionGuards();
        foreach (array_keys(self::PRICES) as $table) {
            $this->priceGuards($table, removable: false);
        }
        $this->contacts(removable: false);
        foreach (self::TABLES as $table) {
            DB::statement("ALTER TABLE {$table} DROP COLUMN deleted_at");
        }
    }

    private function sqlite(): bool
    {
        return DB::getDriverName() === 'sqlite';
    }

    private function contacts(bool $removable): void
    {
        $tables = [
            'clinic_contacts' => ['owner' => 'clinic_id', 'unique' => 'clinic_contacts_normalized_unique', 'primary' => 'clinic_contacts_primary_unique', 'constraint' => 'clinic_contacts_normalized_unique'],
            'branch_contacts' => ['owner' => 'branch_id', 'unique' => 'branch_contacts_normalized_unique', 'primary' => 'branch_contacts_primary_idx', 'constraint' => 'branch_contacts_branch_id_contact_type_normalized_value_key'],
        ];

        foreach ($tables as $table => $names) {
            $live = $removable ? ' WHERE deleted_at IS NULL' : '';
            $primaryLive = $removable ? ' AND deleted_at IS NULL' : '';

            if ($this->sqlite()) {
                $this->rebuildContacts($table, $removable);
            } else {
                if ($removable) {
                    DB::statement("ALTER TABLE {$table} ADD COLUMN deleted_at TIMESTAMP NULL");
                    DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$names['constraint']}");
                } else {
                    DB::statement("DROP INDEX {$names['unique']}");
                    DB::statement("ALTER TABLE {$table} DROP COLUMN deleted_at"); // also drops the partial primary index
                }
                DB::statement("DROP INDEX IF EXISTS {$names['primary']}");
            }

            DB::statement("CREATE UNIQUE INDEX {$names['unique']} ON {$table} ({$names['owner']}, contact_type, normalized_value){$live}");
            DB::statement("CREATE UNIQUE INDEX {$names['primary']} ON {$table} ({$names['owner']}, contact_type) WHERE is_primary = TRUE{$primaryLive}");
        }
    }

    /** SQLite cannot drop a table constraint, so the table is copied. Row ids and the id counter are kept. */
    private function rebuildContacts(string $table, bool $removable): void
    {
        $branch = $table === 'branch_contacts';
        $columns = 'id, clinic_id, '.($branch ? 'branch_id, ' : '').'contact_type, contact_value, normalized_value, is_primary, is_public, created_at';
        $branchColumn = $branch ? 'branch_id BIGINT NOT NULL,' : '';
        $branchKey = $branch ? 'FOREIGN KEY (clinic_id, branch_id) REFERENCES clinic_branches (clinic_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,' : '';
        $deleted = $removable ? 'deleted_at DATETIME NULL,' : '';
        $counter = DB::table('sqlite_sequence')->where('name', $table)->value('seq');

        DB::statement(<<<SQL
            CREATE TABLE {$table}_rebuilt (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clinic_id BIGINT NOT NULL REFERENCES clinics (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
                {$branchColumn}
                contact_type VARCHAR(20) NOT NULL CHECK (contact_type IN ('phone', 'email', 'website')),
                contact_value VARCHAR(512) NOT NULL CHECK (length(trim(contact_value)) > 0 AND length(contact_value) <= 512),
                normalized_value VARCHAR(512) NOT NULL CHECK (length(trim(normalized_value)) > 0 AND length(normalized_value) <= 512),
                is_primary BOOLEAN NOT NULL DEFAULT FALSE,
                is_public BOOLEAN NOT NULL DEFAULT FALSE,
                created_at DATETIME NOT NULL,
                {$deleted}
                {$branchKey}
                CHECK (is_primary IN (FALSE, TRUE)),
                CHECK (is_public IN (FALSE, TRUE))
            )
            SQL);
        DB::statement("INSERT INTO {$table}_rebuilt ({$columns}) SELECT {$columns} FROM {$table}");
        DB::statement("DROP TABLE {$table}");
        DB::statement("ALTER TABLE {$table}_rebuilt RENAME TO {$table}");

        if ($counter !== null) {
            DB::table('sqlite_sequence')->where('name', $table)->delete();
            DB::table('sqlite_sequence')->insert(['name' => $table, 'seq' => $counter]);
        }

        if ($branch) {
            DB::statement('CREATE INDEX branch_contacts_clinic_branch_idx ON branch_contacts (clinic_id, branch_id)');
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER branch_contacts_identity_guard BEFORE UPDATE ON branch_contacts
                WHEN OLD.id IS NOT NEW.id OR OLD.clinic_id IS NOT NEW.clinic_id
                  OR OLD.branch_id IS NOT NEW.branch_id OR OLD.created_at IS NOT NEW.created_at
                BEGIN
                    SELECT RAISE(ABORT, 'Branch contact identity is immutable');
                END
                SQL);
        }
    }

    /** Overlap ignores removed prices, and a price whose start date has arrived cannot be removed. */
    private function priceGuards(string $table, bool $removable): void
    {
        $price = self::PRICES[$table];
        $sqlite = $this->sqlite();
        $today = $sqlite ? "date('now')" : "(now() AT TIME ZONE 'UTC')::date";
        $distinct = $sqlite ? 'IS NOT' : 'IS DISTINCT FROM';
        $same = implode(' AND ', array_map(fn (string $column): string => "o.{$column} = NEW.{$column}", $price['same']));

        $overlap = ($price['active'] ? 'NEW.is_active AND ' : '')
            .($removable ? 'NEW.deleted_at IS NULL AND ' : '')
            ."EXISTS (SELECT 1 FROM {$table} AS o WHERE o.id {$distinct} NEW.id AND {$same}"
            .($price['active'] ? ' AND o.is_active' : '')
            .($removable ? ' AND o.deleted_at IS NULL' : '')
            .' AND (o.effective_to IS NULL OR NEW.effective_from < o.effective_to)'
            .' AND (NEW.effective_to IS NULL OR o.effective_from < NEW.effective_to))';
        $removesHistory = "NEW.deleted_at IS NOT NULL AND OLD.effective_from <= {$today}";

        if ($sqlite) {
            foreach (['overlap_insert' => 'INSERT', 'overlap_update' => 'UPDATE'] as $name => $event) {
                DB::unprepared("DROP TRIGGER {$table}_{$name}");
                DB::unprepared("CREATE TRIGGER {$table}_{$name} BEFORE {$event} ON {$table} WHEN {$overlap}
                    BEGIN SELECT RAISE(ABORT, 'Price periods overlap.'); END");
            }
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_removal");
            if ($removable) {
                DB::unprepared("CREATE TRIGGER {$table}_removal BEFORE UPDATE ON {$table} WHEN {$removesHistory}
                    BEGIN SELECT RAISE(ABORT, 'A started price is history.'); END");
            }

            return;
        }

        $changed = implode(' OR ', array_map(fn (string $column): string => "OLD.{$column} <> NEW.{$column}", $price['terms']));
        $rewrites = "OLD.effective_from <= {$today} AND ({$changed} OR {$price['frozen']}OLD.effective_to IS NOT NULL
            OR NEW.effective_to IS NULL OR NEW.effective_to < {$today})";
        $removal = $removable
            ? "IF {$removesHistory} THEN RAISE EXCEPTION 'A started price is history.' USING ERRCODE = '23514'; END IF;"
            : '';

        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION {$price['function']}() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.effective_from <= {$today} THEN RAISE EXCEPTION 'A started price is history.' USING ERRCODE = '23514'; END IF;
                    RETURN OLD;
                END IF;
                IF TG_OP = 'UPDATE' THEN
                    IF {$price['moved']} THEN RAISE EXCEPTION '{$price['movedMessage']}' USING ERRCODE = '23514'; END IF;
                    {$removal}
                    IF {$rewrites} THEN RAISE EXCEPTION 'A started price is history.' USING ERRCODE = '23514'; END IF;
                END IF;
                PERFORM pg_advisory_xact_lock(hashtextextended({$price['lock']}, 0));
                IF {$overlap} THEN RAISE EXCEPTION 'Price periods overlap.' USING ERRCODE = '23P01'; END IF;
                RETURN NEW;
            END;
            \$\$
            SQL);
    }

    /** A permission may be marked removed only where it could have been deleted, and gains no new references. */
    private function permissionGuards(): void
    {
        $protected = "substr(OLD.code, 1, 7) <> 'custom.' OR EXISTS (SELECT 1 FROM protected_permission_codes WHERE code = OLD.code)";
        $referenced = 'EXISTS (SELECT 1 FROM permission_translations WHERE permission_id = OLD.id AND deleted_at IS NULL)'
            .' OR EXISTS (SELECT 1 FROM role_permissions WHERE permission_id = OLD.id)'
            .' OR EXISTS (SELECT 1 FROM role_permission_change_requests WHERE permission_id = OLD.id)'
            .' OR EXISTS (SELECT 1 FROM role_permission_change_audits WHERE permission_id = OLD.id)';
        $removing = 'NEW.deleted_at IS NOT NULL AND OLD.deleted_at IS NULL';
        $gone = 'EXISTS (SELECT 1 FROM permissions WHERE id = NEW.permission_id AND deleted_at IS NOT NULL)';

        if ($this->sqlite()) {
            DB::unprepared("CREATE TRIGGER permissions_protect_removal BEFORE UPDATE ON permissions WHEN {$removing}
                BEGIN
                    SELECT CASE WHEN {$protected} THEN RAISE(ABORT, 'Protected permission cannot be deleted') END;
                    SELECT CASE WHEN {$referenced} THEN RAISE(ABORT, 'FOREIGN KEY constraint failed: permission is referenced') END;
                END");
            foreach (['role_permissions', 'role_permission_change_requests'] as $table) {
                DB::unprepared("CREATE TRIGGER {$table}_live_permission BEFORE INSERT ON {$table} WHEN {$gone}
                    BEGIN SELECT RAISE(ABORT, 'FOREIGN KEY constraint failed: permission was deleted'); END");
            }

            return;
        }

        DB::unprepared(<<<SQL
            CREATE FUNCTION guard_permission_removal() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF {$removing} THEN
                    IF {$protected} THEN RAISE EXCEPTION 'Protected permission cannot be deleted' USING ERRCODE = '23514'; END IF;
                    IF {$referenced} THEN RAISE EXCEPTION 'permission is referenced' USING ERRCODE = '23503'; END IF;
                END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER permissions_protect_removal BEFORE UPDATE ON permissions
                FOR EACH ROW EXECUTE FUNCTION guard_permission_removal();
            CREATE FUNCTION guard_live_permission() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF {$gone} THEN RAISE EXCEPTION 'permission was deleted' USING ERRCODE = '23503'; END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER role_permissions_live_permission BEFORE INSERT ON role_permissions
                FOR EACH ROW EXECUTE FUNCTION guard_live_permission();
            CREATE TRIGGER role_permission_change_requests_live_permission BEFORE INSERT ON role_permission_change_requests
                FOR EACH ROW EXECUTE FUNCTION guard_live_permission();
            SQL);
    }

    private function dropPermissionGuards(): void
    {
        if ($this->sqlite()) {
            DB::unprepared('DROP TRIGGER permissions_protect_removal');
            DB::unprepared('DROP TRIGGER role_permissions_live_permission');
            DB::unprepared('DROP TRIGGER role_permission_change_requests_live_permission');

            return;
        }

        DB::unprepared('DROP TRIGGER permissions_protect_removal ON permissions;
            DROP TRIGGER role_permissions_live_permission ON role_permissions;
            DROP TRIGGER role_permission_change_requests_live_permission ON role_permission_change_requests;
            DROP FUNCTION guard_permission_removal();
            DROP FUNCTION guard_live_permission();');
    }
};
