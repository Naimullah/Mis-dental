<?php

namespace App\Providers;

use App\Auth\ActiveUserProvider;
use App\Models\Branches\ClinicBranch;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\ConsentTemplates\ConsentTemplateVersion;
use App\Models\DiagnosisCodes\DiagnosisCode;
use App\Models\FindingCodes\FindingCode;
use App\Models\MedicalConditions\MedicalCondition;
use App\Models\MedicalConditions\MedicalConditionTranslation;
use App\Models\Patients\PatientBranchAccess;
use App\Models\Patients\PatientConsent;
use App\Models\Permissions\Permission;
use App\Models\ToothStatusCodes\ToothStatusCode;
use App\Models\Users\User;
use App\Policies\ConsentTemplates\ConsentTemplatePolicy;
use App\Policies\ConsentTemplates\ConsentTemplateVersionPolicy;
use App\Policies\DiagnosisCodes\DiagnosisCodePolicy;
use App\Policies\FindingCodes\FindingCodePolicy;
use App\Policies\MedicalConditions\MedicalConditionPolicy;
use App\Policies\MedicalConditions\MedicalConditionTranslationPolicy;
use App\Policies\PatientBranchAccessPolicy;
use App\Policies\Patients\PatientConsentPolicy;
use App\Policies\ToothStatusCodes\ToothStatusCodePolicy;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Access\PlatformAccess;
use App\Services\Audit\SecurityAuditEvents;
use App\Services\PatientBranchAccessService;
use App\Services\Patients\PatientPortalIdentity;
use App\Services\Patients\VerifiedPatientPortalIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(PatientPortalIdentity::class, VerifiedPatientPortalIdentity::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            // `php artisan serve` drops unlisted variables. Without TEMP and TMP, SQLite on Windows looks for its
            // temporary files in C:\Windows and larger writes fail with "unable to open database file" (error 14).
            ServeCommand::$passthroughVariables = array_values(array_unique([...ServeCommand::$passthroughVariables, 'TEMP', 'TMP']));

            // Laravel scans each migration path one directory deep.
            foreach ($this->app['files']->directories(database_path('migrations')) as $path) {
                $this->loadMigrationsFrom($path);
            }
        }

        // Revoking an account's sessions relies on them being rows that can be deleted.
        if (! $this->app->environment('testing') && config('session.driver') !== 'database') {
            throw new RuntimeException('SESSION_DRIVER must be "database".');
        }

        Auth::provider(
            'active-eloquent',
            fn ($app, array $config) => new ActiveUserProvider(
                $app['hash'],
                $config['model']
            )
        );

        Event::subscribe(SecurityAuditEvents::class);
        Gate::policy(PatientConsent::class, PatientConsentPolicy::class);
        Gate::policy(ConsentTemplate::class, ConsentTemplatePolicy::class);
        Gate::policy(ConsentTemplateVersion::class, ConsentTemplateVersionPolicy::class);
        Gate::policy(FindingCode::class, FindingCodePolicy::class);
        Gate::policy(DiagnosisCode::class, DiagnosisCodePolicy::class);
        Gate::policy(ToothStatusCode::class, ToothStatusCodePolicy::class);
        Gate::policy(MedicalCondition::class, MedicalConditionPolicy::class);
        Gate::policy(MedicalConditionTranslation::class, MedicalConditionTranslationPolicy::class);
        foreach ([
            Permission::VIEW_FINDING_CODES,
            Permission::CREATE_FINDING_CODES,
            Permission::UPDATE_FINDING_CODES,
            Permission::DELETE_FINDING_CODES,
            Permission::RESTORE_FINDING_CODES,
            Permission::VIEW_DIAGNOSIS_CODES,
            Permission::CREATE_DIAGNOSIS_CODES,
            Permission::UPDATE_DIAGNOSIS_CODES,
            Permission::DELETE_DIAGNOSIS_CODES,
            Permission::RESTORE_DIAGNOSIS_CODES,
            Permission::VIEW_TOOTH_STATUS_CODES,
            Permission::CREATE_TOOTH_STATUS_CODES,
            Permission::UPDATE_TOOTH_STATUS_CODES,
            Permission::DELETE_TOOTH_STATUS_CODES,
            Permission::RESTORE_TOOTH_STATUS_CODES,
            Permission::VIEW_PAYMENT_METHODS,
            Permission::CREATE_PAYMENT_METHODS,
            Permission::UPDATE_PAYMENT_METHODS,
            Permission::ARCHIVE_PAYMENT_METHODS,
            Permission::RESTORE_PAYMENT_METHODS,
            Permission::VIEW_MEDICAL_CONDITIONS,
            Permission::CREATE_MEDICAL_CONDITIONS,
            Permission::UPDATE_MEDICAL_CONDITIONS,
            Permission::DELETE_MEDICAL_CONDITIONS,
            Permission::RESTORE_MEDICAL_CONDITIONS,
            Permission::VIEW_MEDICAL_CONDITION_TRANSLATIONS,
            Permission::CREATE_MEDICAL_CONDITION_TRANSLATIONS,
            Permission::UPDATE_MEDICAL_CONDITION_TRANSLATIONS,
            Permission::VIEW_LEGAL_ENTITY_TAX_REGISTRATIONS,
            Permission::MANAGE_LEGAL_ENTITY_TAX_REGISTRATIONS,
        ] as $permission) {
            Gate::define($permission, fn (User $user): bool => $this->grantedByRole($user, $permission));
        }

        Gate::policy(PatientBranchAccess::class, PatientBranchAccessPolicy::class);
        Gate::define(PatientBranchAccessService::VIEW, [PatientBranchAccessPolicy::class, 'viewAny']);
        Gate::define(PatientBranchAccessService::GRANT, [PatientBranchAccessPolicy::class, 'create']);
        Gate::define(PatientBranchAccessService::REVOKE, [PatientBranchAccessPolicy::class, 'revoke']);
        foreach ([
            Permission::VIEW_CLINIC_DASHBOARD,
            Permission::VIEW_CLINIC_BRANCH_DASHBOARD,
            Permission::VIEW_CLINIC_USERS_SCOPED,
            Permission::CREATE_CLINIC_USERS_SCOPED,
            Permission::UPDATE_CLINIC_USERS_SCOPED,
            Permission::UPDATE_CLINIC_USER_STATUS_SCOPED,
            Permission::VIEW_CLINIC_BRANCHES_SCOPED,
            Permission::VIEW_CLINIC_MEMBERSHIPS_SCOPED,
            Permission::MANAGE_CLINIC_MEMBERSHIPS_SCOPED,
            Permission::MANAGE_CLINIC_MEMBERSHIP_ROLES_SCOPED,
            Permission::VIEW_CLINIC_SETTINGS_SCOPED,
            Permission::UPDATE_CLINIC_SETTINGS_SCOPED,
            Permission::VIEW_BRANCH_ADDRESSES_SCOPED,
            Permission::MANAGE_BRANCH_ADDRESSES_SCOPED,
            Permission::VIEW_BRANCH_LICENSES_SCOPED,
            Permission::MANAGE_BRANCH_LICENSES_SCOPED,
            Permission::VERIFY_BRANCH_LICENSES_SCOPED,
        ] as $clinicPermission) {
            Gate::define($clinicPermission, function (User $user) use ($clinicPermission): bool {
                if (! $user->is_active || $user->scope !== 'clinic') {
                    return false;
                }
                $branches = ClinicBranch::query()->whereHas('memberships', fn ($membership) => $membership
                    ->where('user_id', $user->id)
                    ->where('status', 'active')
                    ->whereNull('ends_at'))
                    ->get();
                $access = app(BranchMembershipAccess::class);
                foreach ($branches as $branch) {
                    if (in_array($clinicPermission, $access->permissions($user, $branch), true)) {
                        return true;
                    }
                }

                return false;
            });
        }
        Gate::define(
            Permission::VIEW_AUDIT_LOGS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::VIEW_AUDIT_LOGS)
        );

        $this->configureDefaults();
        $this->configureMasterDataAccess();
        $this->configureClinicAccess();
        Gate::define(
            Permission::VIEW_TEETH,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::VIEW_TEETH)
        );
        foreach ([
            Permission::EXPORT_COUNTRIES,
            Permission::VIEW_TOOTH_SURFACES,
            Permission::CREATE_TOOTH_SURFACES,
            Permission::UPDATE_TOOTH_SURFACES,
            Permission::MANAGE_SURFACE_TRANSLATIONS,
            Permission::MANAGE_TEETH,
            Permission::CREATE_TOOTH_MAPPINGS,
            Permission::VIEW_TOOTH_NUMBERING,
            Permission::MANAGE_TOOTH_NUMBERING,
            Permission::MANAGE_TOOTH_TRANSLATIONS,
            Permission::MANAGE_TOOTH_NUMBERING_TRANSLATIONS,
        ] as $code) {
            Gate::define(
                $code,
                fn (User $user): bool => $this->isPlatformOwner($user)
                    || $this->grantedByRole($user, $code)
            );
        }

        /*
        |--------------------------------------------------------------------------
        | P03.04 — Role Management
        |--------------------------------------------------------------------------
        |
        | Only active platform users explicitly designated
        | as role maintainers can manage role definitions.
        |
        */

        Gate::define(
            Permission::MANAGE_ROLES,
            fn (User $user): bool => (
                $user->is_active
                && $user->scope === 'platform'
                && in_array(
                    (string) $user->id,
                    config('roles.maintainer_ids', []),
                    true
                )
            ) || $this->grantedByRole($user, Permission::MANAGE_ROLES)
        );

        // The older "manage" grant keeps covering view, create and update.
        foreach ([Permission::CREATE_ROLES, Permission::UPDATE_ROLES] as $ability) {
            Gate::define($ability, fn (User $user): bool => $user->can(Permission::MANAGE_ROLES)
                || $this->grantedByRole($user, $ability));
        }
        Gate::define(
            Permission::VIEW_ROLES,
            fn (User $user): bool => $user->can(Permission::CREATE_ROLES)
                || $user->can(Permission::UPDATE_ROLES)
                || $this->grantedByRole($user, Permission::VIEW_ROLES)
        );

        /*
        |--------------------------------------------------------------------------
        | P03.03 — Platform User Management
        |--------------------------------------------------------------------------
        */

        Gate::define(
            Permission::MANAGE_USERS,
            fn (User $user): bool => (
                $user->is_active
                && $user->scope === 'platform'
                && in_array(
                    (string) $user->id,
                    config('accounts.maintainer_ids', []),
                    true
                )
            ) || $this->grantedByRole($user, Permission::MANAGE_USERS)
        );

        /*
        |--------------------------------------------------------------------------
        | User-Role Assignments
        |--------------------------------------------------------------------------
        |
        | The system administrator role must itself carry the assignment grant.
        |
        */

        Gate::define(
            Permission::MANAGE_USER_ROLES,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || ($user->exists && $user->is_active && $user->scope === 'platform'
                    && $user->roles()->system()->where('roles.scope', 'platform')
                        ->whereNull('roles.clinic_id')
                        ->whereIn('roles.code', $user->id === PlatformAccess::localAdminId()
                            ? ['platform_admin', 'local_super_admin'] : ['platform_admin'])
                        ->whereHas('permissions', fn ($query) => $query
                            ->where('permissions.code', Permission::MANAGE_USER_ROLES))
                        ->exists())
        );

        /*
        |--------------------------------------------------------------------------
        | P03.05 — Role Permission Management
        |--------------------------------------------------------------------------
        |
        | Only the configured platform owner can manage
        | role-permission approval workflows.
        |
        | Requirements:
        | - Existing authenticated user
        | - Active platform account
        | - Verified email address
        | - Configured owner ID
        | - Owner identity must match
        |
        | Password verification is performed separately
        | by RolePermissionOwnerAuthorizer.
        |
        | No two-factor authentication is required.
        |
        */

        Gate::define(
            'platform.role-permissions.manage',
            static function (User $user): bool {
                $ownerId = config(
                    'role-permissions.owner_user_id'
                );

                return $user->exists
                    && $user->is_active
                    && $user->scope === 'platform'
                    && $user->hasVerifiedEmail()
                    && is_int($ownerId)
                    && $ownerId > 0
                    && (int) $user->getKey() === $ownerId;
            }
        );

        /*
        |--------------------------------------------------------------------------
        | Permission Translation Management
        |--------------------------------------------------------------------------
        */

        Gate::define(
            Permission::MANAGE_TRANSLATIONS,
            fn (User $user): bool => (
                $user->is_active
                && $user->scope === 'platform'
                && in_array(
                    (string) $user->id,
                    config(
                        'permissions.translation_maintainer_ids',
                        []
                    ),
                    true
                )
            ) || $this->grantedByRole($user, Permission::MANAGE_TRANSLATIONS)
        );

        /*
        |--------------------------------------------------------------------------
        | Permission Definition Management
        |--------------------------------------------------------------------------
        */

        Gate::define(
            Permission::MANAGE_DEFINITIONS,
            fn (User $user): bool => (
                $user->is_active
                && $user->scope === 'platform'
                && in_array(
                    (string) $user->id,
                    config(
                        'permissions.definition_maintainer_ids',
                        []
                    ),
                    true
                )
            ) || $this->grantedByRole($user, Permission::MANAGE_DEFINITIONS)
        );

        /*
        |--------------------------------------------------------------------------
        | Permission Catalog Viewing
        |--------------------------------------------------------------------------
        */

        Gate::define(
            Permission::VIEW_CATALOG,
            fn (User $user): bool => (
                $user->can(
                    Permission::MANAGE_TRANSLATIONS
                )
                || $user->can(
                    Permission::MANAGE_DEFINITIONS
                )
                || ($user->is_active && $user->scope === 'platform' && in_array(
                    (string) $user->id,
                    config('permissions.viewer_ids', []),
                    true
                ))
            ) || $this->grantedByRole($user, Permission::VIEW_CATALOG)
        );
    }

    /**
     * P05.01 clinics: the configured platform owner (for first setup) or a platform role
     * granting the permission. Clinic-scope users never qualify (see PlatformAccess).
     */
    protected function configureClinicAccess(): void
    {
        Gate::define(
            Permission::MANAGE_BRANCH_WORKING_HOURS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_BRANCH_WORKING_HOURS)
        );
        Gate::define(
            Permission::VIEW_BRANCH_WORKING_HOURS,
            fn (User $user): bool => $user->can(Permission::MANAGE_BRANCH_WORKING_HOURS)
                || $this->grantedByRole($user, Permission::VIEW_BRANCH_WORKING_HOURS)
        );

        foreach ([Permission::EDIT_CLINIC_UI_TRANSLATIONS, Permission::REVIEW_CLINIC_UI_TRANSLATIONS] as $ability) {
            Gate::define($ability, fn (User $user): bool => $this->isPlatformOwner($user) || $this->grantedByRole($user, $ability));
        }
        Gate::define(
            Permission::VIEW_CLINIC_UI_TRANSLATIONS,
            fn (User $user): bool => $user->can(Permission::EDIT_CLINIC_UI_TRANSLATIONS)
                || $user->can(Permission::REVIEW_CLINIC_UI_TRANSLATIONS)
                || $this->grantedByRole($user, Permission::VIEW_CLINIC_UI_TRANSLATIONS)
        );

        Gate::define(
            Permission::MANAGE_BRANCH_SUPPORTED_LOCALES,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_BRANCH_SUPPORTED_LOCALES)
        );
        Gate::define(
            Permission::VIEW_BRANCH_SUPPORTED_LOCALES,
            fn (User $user): bool => $user->can(Permission::MANAGE_BRANCH_SUPPORTED_LOCALES)
                || $this->grantedByRole($user, Permission::VIEW_BRANCH_SUPPORTED_LOCALES)
        );

        Gate::define(
            Permission::MANAGE_CLINIC_SUPPORTED_LOCALES,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_CLINIC_SUPPORTED_LOCALES)
        );
        Gate::define(
            Permission::VIEW_CLINIC_SUPPORTED_LOCALES,
            fn (User $user): bool => $user->can(Permission::MANAGE_CLINIC_SUPPORTED_LOCALES)
                || $this->grantedByRole($user, Permission::VIEW_CLINIC_SUPPORTED_LOCALES)
        );

        Gate::define(
            Permission::MANAGE_BRANCH_SETTINGS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_BRANCH_SETTINGS)
        );
        Gate::define(
            Permission::VIEW_BRANCH_SETTINGS,
            fn (User $user): bool => $user->can(Permission::MANAGE_BRANCH_SETTINGS)
                || $this->grantedByRole($user, Permission::VIEW_BRANCH_SETTINGS)
        );

        Gate::define(
            Permission::MANAGE_BRANCH_TRANSLATIONS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_BRANCH_TRANSLATIONS)
        );
        Gate::define(
            Permission::VIEW_BRANCH_TRANSLATIONS,
            fn (User $user): bool => $user->can(Permission::MANAGE_BRANCH_TRANSLATIONS)
                || $this->grantedByRole($user, Permission::VIEW_BRANCH_TRANSLATIONS)
        );
        Gate::define(
            Permission::MANAGE_BRANCH_MEMBERSHIPS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_BRANCH_MEMBERSHIPS)
        );
        Gate::define(
            Permission::VIEW_BRANCH_MEMBERSHIPS,
            fn (User $user): bool => $user->can(Permission::MANAGE_BRANCH_MEMBERSHIPS)
                || $this->grantedByRole($user, Permission::VIEW_BRANCH_MEMBERSHIPS)
        );

        Gate::define(
            Permission::MANAGE_BRANCH_ROLES,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_BRANCH_ROLES)
        );
        Gate::define(
            Permission::VIEW_BRANCH_ROLES,
            fn (User $user): bool => $user->can(Permission::MANAGE_BRANCH_ROLES)
                || $this->grantedByRole($user, Permission::VIEW_BRANCH_ROLES)
        );

        foreach ([Permission::SUBMIT_CROSS_BORDER_APPROVALS, Permission::DECIDE_CROSS_BORDER_APPROVALS] as $ability) {
            Gate::define($ability, fn (User $user): bool => $this->isPlatformOwner($user) || $this->grantedByRole($user, $ability));
        }
        Gate::define(
            Permission::VIEW_CROSS_BORDER_APPROVALS,
            fn (User $user): bool => $user->can(Permission::SUBMIT_CROSS_BORDER_APPROVALS)
                || $user->can(Permission::DECIDE_CROSS_BORDER_APPROVALS)
                || $this->grantedByRole($user, Permission::VIEW_CROSS_BORDER_APPROVALS)
        );

        Gate::define(
            Permission::MANAGE_POSITIONS,
            fn (User $user): bool => $this->isPlatformOwner($user) || $this->grantedByRole($user, Permission::MANAGE_POSITIONS)
        );
        Gate::define(
            Permission::VIEW_POSITIONS,
            fn (User $user): bool => $user->can(Permission::MANAGE_POSITIONS) || $this->grantedByRole($user, Permission::VIEW_POSITIONS)
        );

        Gate::define(
            Permission::MANAGE_DEPARTMENTS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_DEPARTMENTS)
        );
        Gate::define(
            Permission::MANAGE_SERVICE_CATEGORIES,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_SERVICE_CATEGORIES)
        );
        Gate::define(
            Permission::VIEW_SERVICE_CATEGORIES,
            fn (User $user): bool => $user->can(Permission::MANAGE_SERVICE_CATEGORIES)
                || $this->grantedByRole($user, Permission::VIEW_SERVICE_CATEGORIES)
        );
        Gate::define(
            Permission::MANAGE_SERVICE_CATEGORY_TRANSLATIONS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_SERVICE_CATEGORY_TRANSLATIONS)
        );
        Gate::define(Permission::MANAGE_SERVICES, fn (User $user): bool => $this->isPlatformOwner($user)
            || $this->grantedByRole($user, Permission::MANAGE_SERVICES));
        Gate::define(Permission::VIEW_SERVICES, fn (User $user): bool => $user->can(Permission::MANAGE_SERVICES)
            || $this->grantedByRole($user, Permission::VIEW_SERVICES));
        Gate::define(Permission::MANAGE_SERVICE_TRANSLATIONS, fn (User $user): bool => $this->isPlatformOwner($user)
            || $this->grantedByRole($user, Permission::MANAGE_SERVICE_TRANSLATIONS));
        Gate::define(Permission::MANAGE_CLINIC_SERVICES, fn (User $user): bool => $this->isPlatformOwner($user)
            || $this->grantedByRole($user, Permission::MANAGE_CLINIC_SERVICES));
        Gate::define(Permission::VIEW_CLINIC_SERVICES, fn (User $user): bool => $user->can(Permission::MANAGE_CLINIC_SERVICES)
            || $this->grantedByRole($user, Permission::VIEW_CLINIC_SERVICES));
        Gate::define(Permission::MANAGE_CLINIC_SERVICE_TRANSLATIONS, fn (User $user): bool => $this->isPlatformOwner($user)
            || $this->grantedByRole($user, Permission::MANAGE_CLINIC_SERVICE_TRANSLATIONS));
        Gate::define(Permission::MANAGE_CLINIC_SERVICE_PRICES, fn (User $user): bool => $this->isPlatformOwner($user)
            || $this->grantedByRole($user, Permission::MANAGE_CLINIC_SERVICE_PRICES));
        Gate::define(Permission::VIEW_CLINIC_SERVICE_PRICES, fn (User $user): bool => $user->can(Permission::MANAGE_CLINIC_SERVICE_PRICES)
            || $this->grantedByRole($user, Permission::VIEW_CLINIC_SERVICE_PRICES));
        Gate::define(Permission::MANAGE_GENDERS, fn (User $user): bool => $this->isPlatformOwner($user)
            || $this->grantedByRole($user, Permission::MANAGE_GENDERS));
        Gate::define(Permission::VIEW_GENDERS, fn (User $user): bool => $user->can(Permission::MANAGE_GENDERS)
            || $this->grantedByRole($user, Permission::VIEW_GENDERS));
        // P05.04/P05.05 internal announcements: owner for first setup, or a platform role.
        Gate::define(
            Permission::MANAGE_ANNOUNCEMENTS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_ANNOUNCEMENTS)
        );
        Gate::define(
            Permission::VIEW_ANNOUNCEMENTS,
            fn (User $user): bool => $user->can(Permission::MANAGE_ANNOUNCEMENTS)
                || $this->grantedByRole($user, Permission::VIEW_ANNOUNCEMENTS)
        );
        foreach ([Permission::CREATE_ANNOUNCEMENT_POSTS, Permission::UPDATE_ANNOUNCEMENT_POSTS] as $ability) {
            Gate::define($ability, fn (User $user): bool => $user->can(Permission::MANAGE_ANNOUNCEMENTS)
                || $this->grantedByRole($user, $ability));
        }
        Gate::define(Permission::VIEW_ANNOUNCEMENT_TRANSLATIONS, fn (User $user): bool =>
            $user->can(Permission::VIEW_ANNOUNCEMENTS) || $this->grantedByRole($user, Permission::VIEW_ANNOUNCEMENT_TRANSLATIONS));
        foreach ([Permission::CREATE_ANNOUNCEMENT_TRANSLATIONS, Permission::UPDATE_ANNOUNCEMENT_TRANSLATIONS,
            Permission::REMOVE_ANNOUNCEMENT_TRANSLATIONS] as $ability) {
            Gate::define($ability, fn (User $user): bool => $user->can(Permission::MANAGE_ANNOUNCEMENTS)
                || $this->grantedByRole($user, $ability));
        }
        Gate::define(Permission::RESTORE_ANNOUNCEMENT_TRANSLATIONS, fn (User $user): bool =>
            $this->isPlatformOwner($user) || $this->grantedByRole($user, Permission::RESTORE_ANNOUNCEMENT_TRANSLATIONS));
        foreach ([Permission::VIEW_SUBSCRIPTION_PAYMENTS, Permission::CREATE_SUBSCRIPTION_PAYMENTS,
            Permission::UPDATE_SUBSCRIPTION_PAYMENTS] as $ability) {
            Gate::define($ability, fn (User $user): bool => $this->isPlatformOwner($user) || $this->grantedByRole($user, $ability));
        }
        Gate::define(
            Permission::VIEW_DEPARTMENTS,
            fn (User $user): bool => $user->can(Permission::MANAGE_DEPARTMENTS)
                || $this->grantedByRole($user, Permission::VIEW_DEPARTMENTS)
        );

        Gate::define(
            Permission::MANAGE_CLINIC_USERS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_CLINIC_USERS)
        );
        Gate::define(
            Permission::VIEW_CLINIC_USERS,
            fn (User $user): bool => $user->can(Permission::MANAGE_CLINIC_USERS)
                || $this->grantedByRole($user, Permission::VIEW_CLINIC_USERS)
        );

        Gate::define(
            Permission::MANAGE_EMPLOYEES,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_EMPLOYEES)
        );
        Gate::define(
            Permission::VIEW_EMPLOYEES,
            fn (User $user): bool => $user->can(Permission::MANAGE_EMPLOYEES)
                || $this->grantedByRole($user, Permission::VIEW_EMPLOYEES)
        );

        Gate::define(
            Permission::MANAGE_EMPLOYEE_ASSIGNMENTS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_EMPLOYEE_ASSIGNMENTS)
        );
        Gate::define(
            Permission::VIEW_EMPLOYEE_ASSIGNMENTS,
            fn (User $user): bool => $user->can(Permission::MANAGE_EMPLOYEE_ASSIGNMENTS)
                || $this->grantedByRole($user, Permission::VIEW_EMPLOYEE_ASSIGNMENTS)
        );

        // Employee documents (table 106): private HR files; managing implies viewing.
        Gate::define(Permission::MANAGE_EMPLOYEE_DOCUMENTS, fn (User $user): bool => $this->isPlatformOwner($user) || $this->grantedByRole($user, Permission::MANAGE_EMPLOYEE_DOCUMENTS));
        Gate::define(Permission::VIEW_EMPLOYEE_DOCUMENTS, fn (User $user): bool => $user->can(Permission::MANAGE_EMPLOYEE_DOCUMENTS) || $this->grantedByRole($user, Permission::VIEW_EMPLOYEE_DOCUMENTS));

        Gate::define(
            Permission::MANAGE_DENTISTS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_DENTISTS)
        );
        Gate::define(
            Permission::VIEW_DENTISTS,
            fn (User $user): bool => $user->can(Permission::MANAGE_DENTISTS)
                || $this->grantedByRole($user, Permission::VIEW_DENTISTS)
        );

        Gate::define(
            Permission::MANAGE_DENTIST_ASSIGNMENTS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_DENTIST_ASSIGNMENTS)
        );
        Gate::define(
            Permission::VIEW_DENTIST_ASSIGNMENTS,
            fn (User $user): bool => $user->can(Permission::MANAGE_DENTIST_ASSIGNMENTS)
                || $this->grantedByRole($user, Permission::VIEW_DENTIST_ASSIGNMENTS)
        );

        // Dentist service competencies (table 111): each write direction is a separate grant.
        Gate::define(Permission::CREATE_DENTIST_SERVICE_COMPETENCIES, fn (User $user): bool => $this->isPlatformOwner($user)
            || $this->grantedByRole($user, Permission::CREATE_DENTIST_SERVICE_COMPETENCIES)
            || $this->grantedByRole($user, Permission::MANAGE_DENTIST_SERVICE_COMPETENCIES));
        Gate::define(Permission::UPDATE_DENTIST_SERVICE_COMPETENCIES, fn (User $user): bool => $this->isPlatformOwner($user)
            || $this->grantedByRole($user, Permission::UPDATE_DENTIST_SERVICE_COMPETENCIES)
            || $this->grantedByRole($user, Permission::MANAGE_DENTIST_SERVICE_COMPETENCIES));
        Gate::define(Permission::MANAGE_DENTIST_SERVICE_COMPETENCIES, fn (User $user): bool => $user->can(Permission::CREATE_DENTIST_SERVICE_COMPETENCIES)
            || $user->can(Permission::UPDATE_DENTIST_SERVICE_COMPETENCIES));
        Gate::define(Permission::VIEW_DENTIST_SERVICE_COMPETENCIES, fn (User $user): bool => $user->can(Permission::MANAGE_DENTIST_SERVICE_COMPETENCIES)
            || $this->grantedByRole($user, Permission::VIEW_DENTIST_SERVICE_COMPETENCIES));

        // Dentist specialties (table 110): managing implies viewing.
        Gate::define(Permission::MANAGE_DENTIST_SPECIALTIES, fn (User $user): bool => $this->isPlatformOwner($user) || $this->grantedByRole($user, Permission::MANAGE_DENTIST_SPECIALTIES));
        Gate::define(Permission::VIEW_DENTIST_SPECIALTIES, fn (User $user): bool => $user->can(Permission::MANAGE_DENTIST_SPECIALTIES) || $this->grantedByRole($user, Permission::VIEW_DENTIST_SPECIALTIES));

        Gate::define(
            Permission::MANAGE_DEPARTMENT_TRANSLATIONS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_DEPARTMENT_TRANSLATIONS)
        );
        Gate::define(
            Permission::VIEW_DEPARTMENT_TRANSLATIONS,
            fn (User $user): bool => $user->can(Permission::MANAGE_DEPARTMENT_TRANSLATIONS)
                || $this->grantedByRole($user, Permission::VIEW_DEPARTMENT_TRANSLATIONS)
        );

        Gate::define(
            Permission::MANAGE_POSITION_TRANSLATIONS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_POSITION_TRANSLATIONS)
        );
        Gate::define(
            Permission::VIEW_POSITION_TRANSLATIONS,
            fn (User $user): bool => $user->can(Permission::MANAGE_POSITION_TRANSLATIONS)
                || $this->grantedByRole($user, Permission::VIEW_POSITION_TRANSLATIONS)
        );

        Gate::define(
            Permission::MANAGE_BRANCH_CLOSURES,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_BRANCH_CLOSURES)
        );
        Gate::define(
            Permission::VIEW_BRANCH_CLOSURES,
            fn (User $user): bool => $user->can(Permission::MANAGE_BRANCH_CLOSURES)
                || $this->grantedByRole($user, Permission::VIEW_BRANCH_CLOSURES)
        );

        foreach ([Permission::MANAGE_BRANCH_LICENSES, Permission::VERIFY_BRANCH_LICENSES] as $ability) {
            Gate::define($ability, fn (User $user): bool => $this->isPlatformOwner($user) || $this->grantedByRole($user, $ability));
        }
        Gate::define(
            Permission::VIEW_BRANCH_LICENSES,
            fn (User $user): bool => $user->can(Permission::MANAGE_BRANCH_LICENSES)
                || $user->can(Permission::VERIFY_BRANCH_LICENSES)
                || $this->grantedByRole($user, Permission::VIEW_BRANCH_LICENSES)
        );

        Gate::define(
            Permission::MANAGE_BRANCH_CONTACTS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_BRANCH_CONTACTS)
        );
        Gate::define(
            Permission::VIEW_BRANCH_CONTACTS,
            fn (User $user): bool => $user->can(Permission::MANAGE_BRANCH_CONTACTS)
                || $this->grantedByRole($user, Permission::VIEW_BRANCH_CONTACTS)
        );

        Gate::define(
            Permission::MANAGE_CLINIC_TRANSLATIONS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_CLINIC_TRANSLATIONS)
        );

        Gate::define(
            Permission::MANAGE_CLINIC_CONTACTS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_CLINIC_CONTACTS)
        );
        Gate::define(
            Permission::VIEW_CLINIC_CONTACTS,
            fn (User $user): bool => $user->can(Permission::MANAGE_CLINIC_CONTACTS)
                || $this->grantedByRole($user, Permission::VIEW_CLINIC_CONTACTS)
        );

        Gate::define(
            Permission::MANAGE_CLINIC_LEGAL_ENTITIES,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_CLINIC_LEGAL_ENTITIES)
        );
        Gate::define(
            Permission::VIEW_CLINIC_LEGAL_ENTITIES,
            fn (User $user): bool => $user->can(Permission::MANAGE_CLINIC_LEGAL_ENTITIES)
                || $this->grantedByRole($user, Permission::VIEW_CLINIC_LEGAL_ENTITIES)
        );

        Gate::define(
            Permission::MANAGE_CLINIC_ADDRESSES,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_CLINIC_ADDRESSES)
        );
        Gate::define(
            Permission::VIEW_CLINIC_ADDRESSES,
            fn (User $user): bool => $user->can(Permission::MANAGE_CLINIC_ADDRESSES)
                || $this->grantedByRole($user, Permission::VIEW_CLINIC_ADDRESSES)
        );

        /*
         * T02.02 — Branch Addresses
         *
         * Separate permissions from clinic headquarters addresses.
         * Platform owner or explicitly authorized platform roles only.
         */
        Gate::define(
            Permission::MANAGE_BRANCH_ADDRESSES,
            fn (User $user): bool => $user->exists
                && $user->is_active
                && $user->scope === 'platform'
                && (
                    $this->isPlatformOwner($user)
                    || $this->grantedByRole($user, Permission::MANAGE_BRANCH_ADDRESSES)
                )
        );
        Gate::define(
            Permission::VIEW_BRANCH_ADDRESSES,
            fn (User $user): bool => $user->exists
                && $user->is_active
                && $user->scope === 'platform'
                && (
                    $user->can(Permission::MANAGE_BRANCH_ADDRESSES)
                    || $this->grantedByRole($user, Permission::VIEW_BRANCH_ADDRESSES)
                )
        );

        Gate::define(
            Permission::MANAGE_CLINIC_LICENSES,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_CLINIC_LICENSES)
        );
        Gate::define(
            Permission::VERIFY_CLINIC_LICENSES,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::VERIFY_CLINIC_LICENSES)
        );
        Gate::define(
            Permission::VIEW_CLINIC_LICENSES,
            fn (User $user): bool => $user->can(Permission::MANAGE_CLINIC_LICENSES)
                || $user->can(Permission::VERIFY_CLINIC_LICENSES)
                || $this->grantedByRole($user, Permission::VIEW_CLINIC_LICENSES)
        );

        Gate::define(
            Permission::MANAGE_CLINIC_SETTINGS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_CLINIC_SETTINGS)
        );
        Gate::define(
            Permission::VIEW_CLINIC_SETTINGS,
            fn (User $user): bool => $user->can(Permission::MANAGE_CLINIC_SETTINGS)
                || $this->grantedByRole($user, Permission::VIEW_CLINIC_SETTINGS)
        );

        Gate::define(
            Permission::MANAGE_CLINICS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_CLINICS)
        );

        // P05.02 tutorial content: owner for first setup, or a platform role.
        Gate::define(
            Permission::MANAGE_TUTORIALS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_TUTORIALS)
        );
        foreach ([Permission::VIEW_TUTORIAL_STEPS, Permission::CREATE_TUTORIAL_STEPS, Permission::UPDATE_TUTORIAL_STEPS,
            Permission::VIEW_TUTORIAL_STEP_TRANSLATIONS, Permission::CREATE_TUTORIAL_STEP_TRANSLATIONS, Permission::UPDATE_TUTORIAL_STEP_TRANSLATIONS,
            Permission::ARCHIVE_TUTORIAL_STEPS, Permission::RESTORE_TUTORIAL_STEPS] as $ability) {
            Gate::define($ability, fn (User $user): bool => $this->isPlatformOwner($user) || $this->grantedByRole($user, $ability));
        }
        foreach ([Permission::VIEW_TUTORIAL_PROGRESS, Permission::CREATE_TUTORIAL_PROGRESS, Permission::UPDATE_TUTORIAL_PROGRESS,
            Permission::ARCHIVE_TUTORIAL_PROGRESS, Permission::RESTORE_TUTORIAL_PROGRESS] as $ability) {
            Gate::define($ability, fn (User $user): bool => $this->isPlatformOwner($user) || $this->grantedByRole($user, $ability));
        }

        foreach ([Permission::VIEW_SUBSCRIPTION_EVENTS, Permission::MANAGE_SUBSCRIPTION_PLAN_TRANSLATIONS] as $ability) {
            Gate::define($ability, fn (User $user): bool => $this->isPlatformOwner($user) || $this->grantedByRole($user, $ability));
        }
        Gate::define(
            Permission::VIEW_SUBSCRIPTION_PLAN_TRANSLATIONS,
            fn (User $user): bool => $user->can(Permission::MANAGE_SUBSCRIPTION_PLAN_TRANSLATIONS)
                || $this->grantedByRole($user, Permission::VIEW_SUBSCRIPTION_PLAN_TRANSLATIONS)
        );

        Gate::define(
            Permission::MANAGE_SUBSCRIPTION_PLAN_PRICES,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_SUBSCRIPTION_PLAN_PRICES)
        );
        Gate::define(
            Permission::VIEW_SUBSCRIPTION_PLAN_PRICES,
            fn (User $user): bool => $user->can(Permission::MANAGE_SUBSCRIPTION_PLAN_PRICES)
                || $this->grantedByRole($user, Permission::VIEW_SUBSCRIPTION_PLAN_PRICES)
        );

        Gate::define(
            Permission::MANAGE_CLINIC_SUBSCRIPTIONS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_CLINIC_SUBSCRIPTIONS)
        );
        Gate::define(
            Permission::VIEW_CLINIC_SUBSCRIPTIONS,
            fn (User $user): bool => $user->can(Permission::MANAGE_CLINIC_SUBSCRIPTIONS)
                || $this->grantedByRole($user, Permission::VIEW_CLINIC_SUBSCRIPTIONS)
        );

        Gate::define(
            Permission::MANAGE_PLAN_ENTITLEMENTS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_PLAN_ENTITLEMENTS)
        );
        Gate::define(
            Permission::VIEW_PLAN_ENTITLEMENTS,
            fn (User $user): bool => $user->can(Permission::MANAGE_PLAN_ENTITLEMENTS)
                || $this->grantedByRole($user, Permission::VIEW_PLAN_ENTITLEMENTS)
        );

        foreach ([Permission::EDIT_SUBSCRIPTION_PLANS, Permission::CHANGE_SUBSCRIPTION_PLAN_STATUS] as $ability) {
            Gate::define($ability, fn (User $user): bool => $this->isPlatformOwner($user) || $this->grantedByRole($user, $ability));
        }
        Gate::define(
            Permission::VIEW_SUBSCRIPTION_PLANS,
            fn (User $user): bool => $user->can(Permission::EDIT_SUBSCRIPTION_PLANS)
                || $user->can(Permission::CHANGE_SUBSCRIPTION_PLAN_STATUS)
                || $user->can(Permission::VIEW_PLAN_ENTITLEMENTS)
                || $this->grantedByRole($user, Permission::VIEW_SUBSCRIPTION_PLANS)
        );

        // The older "manage" grant keeps covering both create and update.
        foreach ([Permission::CREATE_CLINICS, Permission::UPDATE_CLINICS] as $ability) {
            Gate::define($ability, fn (User $user): bool => $user->can(Permission::MANAGE_CLINICS)
                || $this->grantedByRole($user, $ability));
        }

        Gate::define(
            Permission::VIEW_CLINICS,
            fn (User $user): bool => $user->can(Permission::CREATE_CLINICS)
                || $user->can(Permission::UPDATE_CLINICS)
                || $this->grantedByRole($user, Permission::VIEW_CLINICS)
        );
    }

    private function isPlatformOwner(User $user): bool
    {
        $ownerId = config('role-permissions.owner_user_id');

        return $user->exists
            && $user->is_active
            && $user->scope === 'platform'
            && is_int($ownerId)
            && $ownerId > 0
            && (int) $user->getKey() === $ownerId;
    }

    /**
     * Role-based access (P03): the permission is granted through one of the user's platform
     * roles. Role-permission changes remain owner-only.
     */
    private function grantedByRole(User $user, string $permission): bool
    {
        return app(PlatformAccess::class)->allows($user, $permission);
    }

    /**
     * Configure default behaviors.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction()
        );

        // The strong policy applies to every deployed environment; the breach check, which calls
        // an external service, stays in production.
        Password::defaults(function (): ?Password {
            if (app()->environment(['local', 'testing'])) {
                return null;
            }

            $rule = Password::min(12)->mixedCase()->letters()->numbers()->symbols();

            return app()->isProduction() ? $rule->uncompromised() : $rule;
        });
    }

    /**
     * Temporary master-data gate until
     * the complete RBAC foundation exists.
     *
     * Closed by default in production.
     */
    protected function configureMasterDataAccess(): void
    {
        Gate::define(
            'manage-master-data',
            fn (User $user): bool => (
                ! app()->isProduction()
                && $user->is_active
                && $user->scope === 'platform'
                && (bool) config(
                    'master_data.open_access'
                )
            ) || $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_MASTER_DATA)
        );

        // Country writes need the platform owner or a role grant: the local open-access
        // switch never applies. The owner cannot hold roles (no self-assignment).
        Gate::define(
            'manage-countries',
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_MASTER_DATA)
        );

        foreach ([
            Permission::VIEW_ADMINISTRATIVE_AREA_TRANSLATIONS, Permission::CREATE_ADMINISTRATIVE_AREA_TRANSLATIONS,
            Permission::UPDATE_ADMINISTRATIVE_AREA_TRANSLATIONS,
            Permission::VIEW_ADMINISTRATIVE_AREAS, Permission::CREATE_ADMINISTRATIVE_AREAS,
            Permission::UPDATE_ADMINISTRATIVE_AREAS, Permission::ARCHIVE_ADMINISTRATIVE_AREAS,
            Permission::RESTORE_ADMINISTRATIVE_AREAS, Permission::EXPORT_ADMINISTRATIVE_AREAS,
        ] as $ability) {
            Gate::define($ability, fn (User $user): bool => $this->isPlatformOwner($user) || $this->grantedByRole($user, $ability));
        }

        // Country languages (table 089): the platform owner or a role grant for each permission; the open-access switch never applies.
        foreach ([Permission::VIEW_COUNTRY_LOCALES, Permission::CREATE_COUNTRY_LOCALES, Permission::UPDATE_COUNTRY_LOCALES] as $ability) {
            Gate::define($ability, fn (User $user): bool => $this->isPlatformOwner($user) || $this->grantedByRole($user, $ability));
        }

        // Identity document types (table 092): the platform owner or a role grant for each permission; the open-access switch never applies.
        foreach ([
            Permission::VIEW_IDENTITY_DOCUMENT_TYPES, Permission::CREATE_IDENTITY_DOCUMENT_TYPES, Permission::UPDATE_IDENTITY_DOCUMENT_TYPES,
            Permission::VIEW_IDENTITY_DOCUMENT_TYPE_TRANSLATIONS, Permission::CREATE_IDENTITY_DOCUMENT_TYPE_TRANSLATIONS,
            Permission::UPDATE_IDENTITY_DOCUMENT_TYPE_TRANSLATIONS,
        ] as $ability) {
            Gate::define($ability, fn (User $user): bool => $this->isPlatformOwner($user) || $this->grantedByRole($user, $ability));
        }

        // Public holidays (table 093): the platform owner or a role grant for each permission; the open-access switch never applies.
        foreach ([Permission::VIEW_PUBLIC_HOLIDAYS, Permission::CREATE_PUBLIC_HOLIDAYS, Permission::UPDATE_PUBLIC_HOLIDAYS, Permission::CONFIRM_PUBLIC_HOLIDAYS, Permission::CANCEL_PUBLIC_HOLIDAYS] as $ability) {
            Gate::define($ability, fn (User $user): bool => $this->isPlatformOwner($user) || $this->grantedByRole($user, $ability));
        }

        // Exchange rates (table 145): the platform owner or a role grant for each permission; the open-access switch never applies.
        foreach ([Permission::VIEW_EXCHANGE_RATES, Permission::CREATE_EXCHANGE_RATES, Permission::UPDATE_EXCHANGE_RATES, Permission::ARCHIVE_EXCHANGE_RATES, Permission::RESTORE_EXCHANGE_RATES] as $ability) {
            Gate::define($ability, fn (User $user): bool => $this->isPlatformOwner($user) || $this->grantedByRole($user, $ability));
        }

        foreach ([Permission::VIEW_MEDICINES, Permission::CREATE_MEDICINES, Permission::UPDATE_MEDICINES,
            Permission::DELETE_MEDICINES, Permission::RESTORE_MEDICINES] as $ability) {
            Gate::define($ability, fn (User $user): bool => $this->isPlatformOwner($user) || $this->grantedByRole($user, $ability));
        }
        foreach ([Permission::VIEW_INGREDIENTS, Permission::CREATE_INGREDIENTS, Permission::UPDATE_INGREDIENTS,
            Permission::DELETE_INGREDIENTS, Permission::RESTORE_INGREDIENTS] as $ability) {
            Gate::define($ability, fn (User $user): bool => $this->isPlatformOwner($user) || $this->grantedByRole($user, $ability));
        }
        foreach ([Permission::VIEW_MEDICINE_INGREDIENTS, Permission::CREATE_MEDICINE_INGREDIENTS, Permission::UPDATE_MEDICINE_INGREDIENTS,
            Permission::REMOVE_MEDICINE_INGREDIENTS, Permission::RESTORE_MEDICINE_INGREDIENTS] as $ability) {
            Gate::define($ability, fn (User $user): bool => $this->isPlatformOwner($user) || $this->grantedByRole($user, $ability));
        }

        // Specialties (table 109): the platform owner or a role grant for each permission; the open-access switch never applies.
        foreach ([Permission::VIEW_SPECIALTIES, Permission::CREATE_SPECIALTIES, Permission::UPDATE_SPECIALTIES] as $ability) {
            Gate::define($ability, fn (User $user): bool => $this->isPlatformOwner($user) || $this->grantedByRole($user, $ability));
        }

        // Measurement units (table 122): the platform owner or a role grant for each permission; the open-access switch never applies.
        foreach ([Permission::VIEW_MEASUREMENT_UNITS, Permission::CREATE_MEASUREMENT_UNITS, Permission::UPDATE_MEASUREMENT_UNITS] as $ability) {
            Gate::define($ability, fn (User $user): bool => $this->isPlatformOwner($user) || $this->grantedByRole($user, $ability));
        }

        // Reference translation writes: the owner or a role grant, never the open-access switch.
        Gate::define(
            'manage-reference-translations',
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_MASTER_DATA)
        );

        Gate::define(
            Permission::MANAGE_MASTER_DATA,
            fn (User $user): bool => $user->can('manage-master-data')
        );
    }
}
