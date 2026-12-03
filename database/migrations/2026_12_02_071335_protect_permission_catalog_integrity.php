<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /*
    |--------------------------------------------------------------------------
    | Frozen protected permission catalog
    |--------------------------------------------------------------------------
    |
    | Replace the empty array below with the existing catalog codes
    | returned by Command 3.
    |
    | Do not introduce new permission definitions.
    |
    */

    private const PROTECTED_CODES = [
        'platform.permissions.definitions.manage',
        'platform.roles.manage',
        'platform.users.manage',
        'platform.permissions.view',
        'platform.master_data.manage',
        'platform.teeth.view',
        'platform.teeth.translations.manage',
        'platform.tooth_numbering.translations.manage',
        'platform.tooth_numbering.view',
        'platform.tooth_numbering.manage',
        'platform.clinic_subscriptions.view',
        'platform.clinic_subscriptions.manage',
        'platform.plan_entitlements.view',
        'platform.plan_entitlements.manage',
        'platform.subscription_plans.view',
        'platform.subscription_plans.edit',
        'platform.subscription_plans.status',
        'platform.clinics.view',
        'platform.clinics.translations.manage',
        'platform.clinic_settings.view',
        'platform.clinic_legal_entities.view',
        'platform.legal_entity_tax_registrations.view',
        'platform.legal_entity_tax_registrations.manage',
        'platform.clinic_legal_entities.manage',
        'platform.clinic_addresses.view',
        'platform.clinic_contacts.view',
        'platform.clinic_contacts.manage',
        'platform.clinic_addresses.manage',
        'platform.branch_addresses.view',
        'platform.branch_contacts.view',
        'platform.branch_contacts.manage',
        'platform.branch_addresses.manage',
        'platform.clinic_licenses.view',
        'platform.branch_working_hours.view',
        'platform.branch_working_hours.manage',
        'platform.clinic_ui_translations.view',
        'platform.clinic_ui_translations.edit',
        'platform.clinic_ui_translations.review',
        'platform.branch_supported_locales.view',
        'platform.branch_supported_locales.manage',
        'platform.clinic_supported_locales.view',
        'platform.clinic_supported_locales.manage',
        'platform.branch_settings.view',
        'platform.branch_settings.manage',
        'platform.branch_translations.view',
        'platform.branch_translations.manage',
        'platform.user_branch_memberships.view',
        'platform.user_branch_memberships.manage',
        'platform.user_branch_roles.view',
        'platform.user_branch_roles.manage',
        'platform.cross_border_approvals.view',
        'platform.cross_border_approvals.submit',
        'platform.cross_border_approvals.decide',
        'platform.subscription_plan_prices.view',
        'platform.subscription_plan_prices.manage',
        'platform.subscription_events.view',
        'platform.subscription_plan_translations.view',
        'platform.subscription_plan_translations.manage',
        'platform.positions.view',
        'platform.positions.manage',
        'platform.departments.view',
        'platform.departments.manage',
        'platform.announcements.view',
        'platform.announcements.manage',
        'platform.clinic_users.view',
        'platform.clinic_users.manage',
        'platform.employees.view',
        'platform.employees.manage',
        'platform.employee_assignments.view',
        'platform.employee_assignments.manage',
        'platform.dentists.view',
        'platform.dentists.manage',
        'platform.dentist_assignments.view',
        'platform.dentist_assignments.manage',
        'platform.department_translations.view',
        'platform.department_translations.manage',
        'platform.position_translations.view',
        'platform.position_translations.manage',
        'platform.branch_closures.view',
        'platform.branch_closures.manage',
        'platform.branch_licenses.view',
        'platform.branch_licenses.manage',
        'platform.branch_licenses.verify',
        'platform.clinic_licenses.manage',
        'platform.clinic_licenses.verify',
        'platform.clinic_settings.manage',
        'platform.clinics.manage',
        'platform.tutorials.manage',
        'platform.audit_logs.view',
        'platform.permissions.translations.manage',
    ];

    private const TRIGGERS = [
        'permissions_validate_insert',
        'permissions_validate_update',
        'permissions_immutable_identity',
        'permissions_prevent_replacement',
        'permissions_protect_deletion',
        'protected_permission_codes_no_insert',
        'protected_permission_codes_no_update',
        'protected_permission_codes_no_delete',
    ];

    public function up(): void
    {
        $this->requireSqlite();

        if (self::PROTECTED_CODES === []) {
            throw new RuntimeException(
                'The protected permission catalog snapshot is empty.'
            );
        }

        DB::transaction(function (): void {
            $this->validateExistingRecords();

            Schema::create(
                'protected_permission_codes',
                function (Blueprint $table): void {
                    $table->string('code', 120)->primary();
                }
            );

            $this->initializeProtectedCodes();
            $this->createValidationTriggers();
            $this->createIdentityTrigger();
            $this->createReplacementTrigger();
            $this->createDeletionTrigger();
            $this->protectRegistry();
        });
    }

    private function requireSqlite(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException(
                'Permission catalog guards require an approved '
                .'implementation for this database driver.'
            );
        }
    }

    private function invalidDefinition(string $row): string
    {
        return <<<SQL
        typeof({$row}.code) <> 'text'
        OR length({$row}.code) NOT BETWEEN 1 AND 120
        OR instr({$row}.code, char(0)) > 0
        OR {$row}.code GLOB '*[^a-z0-9_.]*'
        OR {$row}.code NOT GLOB '[a-z]*'
        OR instr({$row}.code, '.') = 0
        OR substr({$row}.code, -1, 1) = '.'
        OR {$row}.code GLOB '*.[^a-z]*'
        OR typeof({$row}.description) <> 'text'
        OR length({$row}.description) > 255
        OR instr({$row}.description, char(0)) > 0
    SQL;
    }

    private function validateExistingRecords(): void
    {
        $foreignKeys = DB::selectOne('PRAGMA foreign_keys');

        if ((int) $foreignKeys->foreign_keys !== 1) {
            throw new RuntimeException(
                'SQLite foreign key enforcement must be enabled.'
            );
        }

        $invalid = DB::table('permissions as p')
            ->whereRaw($this->invalidDefinition('p'))
            ->count();

        if ($invalid > 0) {
            throw new RuntimeException(
                "Found {$invalid} invalid permission records. "
                .'Owner-approved reconciliation is required.'
            );
        }

        foreach (self::PROTECTED_CODES as $code) {
            if (
                ! is_string($code)
                || strlen($code) > 120
                || ! preg_match(
                    '/\A[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+\z/',
                    $code
                )
            ) {
                throw new RuntimeException(
                    'Invalid protected permission code snapshot.'
                );
            }
        }

        if (
            count(self::PROTECTED_CODES)
            !== count(array_unique(self::PROTECTED_CODES))
        ) {
            throw new RuntimeException(
                'Duplicate protected permission codes.'
            );
        }
    }

    private function initializeProtectedCodes(): void
    {
        $records = array_map(
            static fn (string $code): array => ['code' => $code],
            self::PROTECTED_CODES
        );

        foreach (array_chunk($records, 100) as $chunk) {
            DB::table('protected_permission_codes')->insert($chunk);
        }
    }

    private function createValidationTriggers(): void
    {
        $invalid = $this->invalidDefinition('NEW');

        DB::unprepared(<<<SQL
            CREATE TRIGGER permissions_validate_insert
            BEFORE INSERT ON permissions
            FOR EACH ROW
            WHEN {$invalid}
            BEGIN
                SELECT RAISE(
                    ABORT,
                    'Invalid permission definition'
                );
            END
        SQL);

        DB::unprepared(<<<SQL
            CREATE TRIGGER permissions_validate_update
            BEFORE UPDATE ON permissions
            FOR EACH ROW
            WHEN {$invalid}
            BEGIN
                SELECT RAISE(
                    ABORT,
                    'Invalid permission definition'
                );
            END
        SQL);
    }

    private function createIdentityTrigger(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER permissions_immutable_identity
            BEFORE UPDATE ON permissions
            FOR EACH ROW
            WHEN NEW.id IS NOT OLD.id
                OR NEW.code IS NOT OLD.code
            BEGIN
                SELECT RAISE(
                    ABORT,
                    'Permission identifiers are immutable'
                );
            END
        SQL);
    }

    private function createReplacementTrigger(): void
    {
        DB::unprepared(<<<'SQL'
        CREATE TRIGGER permissions_prevent_replacement
        BEFORE INSERT ON permissions
        FOR EACH ROW
        BEGIN
            SELECT CASE
                WHEN EXISTS (
                    SELECT 1
                    FROM permissions
                    WHERE code = NEW.code
                )
                THEN RAISE(
                    ABORT,
                    'UNIQUE constraint failed: permissions.code'
                )
            END;

            SELECT CASE
                WHEN EXISTS (
                    SELECT 1
                    FROM permissions
                    WHERE id = NEW.id
                )
                THEN RAISE(
                    ABORT,
                    'UNIQUE constraint failed: permissions.id'
                )
            END;
        END
    SQL);
    }

    private function createDeletionTrigger(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER permissions_protect_deletion
            BEFORE DELETE ON permissions
            FOR EACH ROW
            BEGIN
                SELECT CASE
                    WHEN substr(OLD.code, 1, 7) <> 'custom.'
                    OR EXISTS (
                        SELECT 1
                        FROM protected_permission_codes
                        WHERE code = OLD.code
                    )
                    THEN RAISE(
                        ABORT,
                        'Protected permission cannot be deleted'
                    )
                END;

                SELECT CASE
                    WHEN EXISTS (
                        SELECT 1
                        FROM permission_translations
                        WHERE permission_id = OLD.id
                    )
                    OR EXISTS (
                        SELECT 1
                        FROM role_permissions
                        WHERE permission_id = OLD.id
                    )
                    OR EXISTS (
                        SELECT 1
                        FROM role_permission_change_requests
                        WHERE permission_id = OLD.id
                    )
                    OR EXISTS (
                        SELECT 1
                        FROM role_permission_change_audits
                        WHERE permission_id = OLD.id
                    )
                    THEN RAISE(
                        ABORT,
                        'FOREIGN KEY constraint failed: permission is referenced'
                    )
                END;
            END
        SQL);
    }

    private function protectRegistry(): void
    {
        foreach (['INSERT', 'UPDATE', 'DELETE'] as $operation) {
            $name = 'protected_permission_codes_no_'
                .strtolower($operation);

            DB::unprepared(<<<SQL
                CREATE TRIGGER {$name}
                BEFORE {$operation} ON protected_permission_codes
                FOR EACH ROW
                BEGIN
                    SELECT RAISE(
                        ABORT,
                        'Protected permission registry is immutable'
                    );
                END
            SQL);
        }
    }

    public function down(): void
    {
        $this->requireSqlite();

        DB::transaction(function (): void {
            foreach (array_reverse(self::TRIGGERS) as $trigger) {
                DB::unprepared(
                    "DROP TRIGGER IF EXISTS {$trigger}"
                );
            }

            Schema::dropIfExists('protected_permission_codes');
        });
    }
};
