<?php

namespace App\Http\Middleware;

use App\Models\Branches\ClinicBranch;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Services\Access\BranchMembershipAccess;
use App\Support\InterfaceLocales;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user(),
            ],
            'locale' => app()->getLocale(),
            'direction' => app(InterfaceLocales::class)->direction(app()->getLocale()),
            'locales' => collect(app(InterfaceLocales::class)->enabled())
                ->map(fn (array $locale, string $code): array => ['code' => $code, 'name' => $locale['name']])
                ->values(),
            'translations' => fn (): array => $this->translations(app()->getLocale()),
            'can' => [
                'manageMasterData' => fn (): bool => $request->user()?->can('manage-master-data') ?? false,
                'viewPermissionCatalog' => fn (): bool => $request->user()?->can(Permission::VIEW_CATALOG) ?? false,
                'managePlatformUsers' => fn (): bool => $request->user()?->can(Permission::MANAGE_USERS) ?? false,
                'manageRoles' => fn (): bool => $request->user()?->can(Permission::MANAGE_ROLES) ?? false,
                'viewRoles' => fn (): bool => $request->user()?->can(Permission::VIEW_ROLES) ?? false,
                'viewClinicSubscriptions' => fn (): bool => $request->user()?->can(Permission::VIEW_CLINIC_SUBSCRIPTIONS) ?? false,
                'viewSubscriptionPlans' => fn (): bool => $request->user()?->can(Permission::VIEW_SUBSCRIPTION_PLANS) ?? false,
                'viewPositions' => fn (): bool => $request->user()?->can(Permission::VIEW_POSITIONS) ?? false,
                'viewServiceCategories' => fn (): bool => $request->user()?->can(Permission::VIEW_SERVICE_CATEGORIES) ?? false,
                'viewServices' => fn (): bool => $request->user()?->can(Permission::VIEW_SERVICES) ?? false,
                'viewClinicServices' => fn (): bool => $request->user()?->can(Permission::VIEW_CLINIC_SERVICES) ?? false,
                'viewMedicalConditions' => fn (): bool => $request->user()?->can(Permission::VIEW_MEDICAL_CONDITIONS) ?? false,
                'viewGenders' => fn (): bool => $request->user()?->can(Permission::VIEW_GENDERS) ?? false,
                'viewDepartments' => fn (): bool => $request->user()?->can(Permission::VIEW_DEPARTMENTS) ?? false,
                'viewClinicUsers' => fn (): bool => $request->user()?->can(Permission::VIEW_CLINIC_USERS) ?? false,
                'viewEmployees' => fn (): bool => $request->user()?->can(Permission::VIEW_EMPLOYEES) ?? false,
                'viewEmployeeAssignments' => fn (): bool => $request->user()?->can(Permission::VIEW_EMPLOYEE_ASSIGNMENTS) ?? false,
                'viewDentists' => fn (): bool => $request->user()?->can(Permission::VIEW_DENTISTS) ?? false,
                'viewDentistAssignments' => fn (): bool => $request->user()?->can(Permission::VIEW_DENTIST_ASSIGNMENTS) ?? false,
                'viewDepartmentTranslations' => fn (): bool => $request->user()?->can(Permission::VIEW_DEPARTMENT_TRANSLATIONS) ?? false,
                'viewPositionTranslations' => fn (): bool => $request->user()?->can(Permission::VIEW_POSITION_TRANSLATIONS) ?? false,
                'viewClinics' => fn (): bool => $request->user()?->can(Permission::VIEW_CLINICS) ?? false,
                'viewClinicSettings' => fn (): bool => $request->user()?->can(Permission::VIEW_CLINIC_SETTINGS) ?? false,
                'viewClinicAddresses' => fn (): bool => $request->user()?->can(Permission::VIEW_CLINIC_ADDRESSES) ?? false,
                'viewBranchAddresses' => fn (): bool => $request->user()?->can(Permission::VIEW_BRANCH_ADDRESSES) ?? false,
                'viewBranchContacts' => fn (): bool => $request->user()?->can(Permission::VIEW_BRANCH_CONTACTS) ?? false,
                'viewBranchSupportedLocales' => fn (): bool => $request->user()?->can(Permission::VIEW_BRANCH_SUPPORTED_LOCALES) ?? false,
                'viewClinicUiTranslations' => fn (): bool => $request->user()?->can(Permission::VIEW_CLINIC_UI_TRANSLATIONS) ?? false,
                'viewClinicSupportedLocales' => fn (): bool => $request->user()?->can(Permission::VIEW_CLINIC_SUPPORTED_LOCALES) ?? false,
                'viewBranchSettings' => fn (): bool => $request->user()?->can(Permission::VIEW_BRANCH_SETTINGS) ?? false,
                'viewBranchTranslations' => fn (): bool => $request->user()?->can(Permission::VIEW_BRANCH_TRANSLATIONS) ?? false,
                'viewBranchMemberships' => fn (): bool => $request->user()?->can(Permission::VIEW_BRANCH_MEMBERSHIPS) ?? false,
                'viewBranchClosures' => fn (): bool => $request->user()?->can(Permission::VIEW_BRANCH_CLOSURES) ?? false,
                'viewBranchWorkingHours' => fn (): bool => $request->user()?->can(Permission::VIEW_BRANCH_WORKING_HOURS) ?? false,
                'viewBranchLicenses' => fn (): bool => $request->user()?->can(Permission::VIEW_BRANCH_LICENSES) ?? false,
                'viewClinicContacts' => fn (): bool => $request->user()?->can(Permission::VIEW_CLINIC_CONTACTS) ?? false,
                'viewClinicLicenses' => fn (): bool => $request->user()?->can(Permission::VIEW_CLINIC_LICENSES) ?? false,
                'viewClinicLegalEntities' => fn (): bool => $request->user()?->can(Permission::VIEW_CLINIC_LEGAL_ENTITIES) ?? false,
                'viewLegalEntityTaxRegistrations' => fn (): bool => $request->user()?->can(Permission::VIEW_LEGAL_ENTITY_TAX_REGISTRATIONS) ?? false,
                'viewToothNumbering' => fn (): bool => $request->user()?->can(Permission::VIEW_TOOTH_NUMBERING) ?? false,
                'viewTeeth' => fn (): bool => $request->user()?->can(Permission::VIEW_TEETH) ?? false,
                'manageClinics' => fn (): bool => $request->user()?->can(Permission::MANAGE_CLINICS) ?? false,
                'manageTutorials' => fn (): bool => $request->user()?->can(Permission::MANAGE_TUTORIALS) ?? false,
                'manageUserRoles' => fn (): bool => $request->user()?->can(Permission::MANAGE_USER_ROLES) ?? false,
                'viewAuditLogs' => fn (): bool => $request->user()?->can(Permission::VIEW_AUDIT_LOGS) ?? false,
                'manageRolePermissions' => fn (): bool => $request->user()?->can('platform.role-permissions.manage') ?? false,
                'clinicDashboard' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_CLINIC_DASHBOARD),
                'clinicBranchDashboard' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_CLINIC_BRANCH_DASHBOARD),
                'clinicUsersView' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_CLINIC_USERS_SCOPED),
                'clinicUsersCreate' => fn (): bool => $this->hasClinicPermission($request, Permission::CREATE_CLINIC_USERS_SCOPED),
                'clinicBranchesView' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_CLINIC_BRANCHES_SCOPED),
                'clinicMembershipsView' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_CLINIC_MEMBERSHIPS_SCOPED),
                'clinicPatientsView' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_PATIENTS),
                'clinicRoomsView' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_CLINIC_ROOMS),
                'dentistSchedulesView' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_DENTIST_SCHEDULES),
                'appointmentsView' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_APPOINTMENTS),
                'documentNumberingPoliciesView' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_DOCUMENT_NUMBERING_POLICIES),
                'appointmentEventsView' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_APPOINTMENT_EVENTS),
                'clinicGendersView' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_BRANCH_GENDERS),
                'clinicSettingsView' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_CLINIC_SETTINGS_SCOPED),
            ],
            'clinicContext' => function () use ($request): ?array {
                $user = $request->user();
                if (! $user || $user->scope !== 'clinic') {
                    return null;
                }
                $branch = ClinicBranch::query()
                    ->whereHas('memberships', fn ($membership) => $membership
                        ->where('user_id', $user->id)
                        ->where('status', 'active')
                        ->whereNull('ends_at'))
                    ->orderBy('is_main_branch', 'desc')
                    ->orderBy('id')
                    ->first();
                if (! $branch) {
                    return null;
                }
                $clinic = $branch->clinic;

                return ['clinic_id' => $clinic->id, 'clinic_code' => $clinic->code, 'clinic_name' => $clinic->name,
                    'consentTemplates' => $user->can('viewAny', [ConsentTemplate::class, $clinic->id]),
                    'medicalConditions' => in_array(Permission::VIEW_BRANCH_MEDICAL_CONDITIONS, app(BranchMembershipAccess::class)->permissions($user, $branch), true),
                    'branch_id' => $branch->id, 'branch_code' => $branch->code];
            },
            'localeManagementUrl' => fn (): ?string => $this->localeManagementUrl($request),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    private function hasClinicPermission(Request $request, string $permission): bool
    {
        $user = $request->user();
        if (! $user || $user->scope !== 'clinic' || ! $user->is_active) {
            return false;
        }
        $access = app(BranchMembershipAccess::class);
        foreach (ClinicBranch::query()->whereHas('memberships', fn ($membership) => $membership
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->whereNull('ends_at'))->get() as $branch) {
            if (in_array($permission, $access->permissions($user, $branch), true)) {
                return true;
            }
        }

        return false;
    }

    private function localeManagementUrl(Request $request): ?string
    {
        $name = 'platform.master-data.locales.index';

        if (! Route::has($name) || ! $request->user()?->can('viewAny', Locale::class)) {
            return null;
        }

        return route($name, absolute: false);
    }

    /**
     * Interface strings for the fallback chain (e.g. fa-AF → fa → en). More specific
     * files win; keys missing everywhere show the English source text.
     *
     * @return array<string, string>
     */
    private function translations(string $locale): array
    {
        $merged = [];

        foreach (array_reverse(app(InterfaceLocales::class)->chain($locale)) as $code) {
            $path = lang_path($code.'.json');

            if (! is_file($path)) {
                continue;
            }

            $translations = json_decode((string) file_get_contents($path), true);

            if (is_array($translations)) {
                $merged = array_replace($merged, array_filter($translations, fn (mixed $value): bool => is_string($value) && $value !== ''));
            }
        }

        return $merged;
    }
}
