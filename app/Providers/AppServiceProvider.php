<?php
namespace App\Providers;

use App\Auth\ActiveUserProvider;
use App\Models\Permission;
use App\Models\User;
use App\Services\Access\PlatformAccess;
use App\Services\Audit\SecurityAuditEvents;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Auth::provider(
            'active-eloquent',
            fn ($app, array $config) =>
                new ActiveUserProvider(
                    $app['hash'],
                    $config['model']
                )
        );

        Event::subscribe(SecurityAuditEvents::class);
        Gate::define(
            Permission::VIEW_AUDIT_LOGS,
            fn (User $user): bool => $user->can(Permission::MANAGE_USER_ROLES)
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
        | Existing owner-only authorization.
        | Preserved without modification.
        |
        */

        Gate::define(
            Permission::MANAGE_USER_ROLES,
            fn (User $user): bool =>
                $user->exists
                && $user->is_active
                && $user->scope === 'platform'
                && $user->id === config(
                    'role-permissions.owner_user_id'
                )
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
                || in_array(
                    (string) $user->id,
                    config('permissions.viewer_ids', []),
                    true
                )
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
            Permission::MANAGE_LEGAL_ENTITY_TAX_REGISTRATIONS,
            fn (User $user): bool => $this->isPlatformOwner($user)
                || $this->grantedByRole($user, Permission::MANAGE_LEGAL_ENTITY_TAX_REGISTRATIONS)
        );
        Gate::define(
            Permission::VIEW_LEGAL_ENTITY_TAX_REGISTRATIONS,
            fn (User $user): bool => $user->can(Permission::MANAGE_LEGAL_ENTITY_TAX_REGISTRATIONS)
                || $this->grantedByRole($user, Permission::VIEW_LEGAL_ENTITY_TAX_REGISTRATIONS)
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

        Gate::define(
            Permission::VIEW_CLINICS,
            fn (User $user): bool => $user->can(Permission::MANAGE_CLINICS)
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
     * roles. User-role assignment and role-permission changes are deliberately NOT role-based
     * (they stay owner-only), so no role holder can promote themselves.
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

        Password::defaults(
            fn (): ?Password =>
                app()->isProduction()
                    ? Password::min(12)
                        ->mixedCase()
                        ->letters()
                        ->numbers()
                        ->symbols()
                        ->uncompromised()
                    : null
        );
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
                && (bool) config(
                    'master_data.open_access'
                )
            ) || $this->grantedByRole($user, Permission::MANAGE_MASTER_DATA)
        );

        Gate::define(
            Permission::MANAGE_MASTER_DATA,
            fn (User $user): bool =>
                $user->can('manage-master-data')
        );
    }
}
