<?php

namespace App\Http\Middleware;

use App\Models\Branches\ClinicBranch;
use App\Models\ConsentTemplates\ConsentTemplate;
use App\Models\Localization\Locale;
use App\Models\Permissions\Permission;
use App\Policies\ClinicUiTranslationOverridePolicy;
use App\Policies\DentalLaboratoryPolicy;
use App\Policies\LaboratoryInvoicePolicy;
use App\Policies\SupplierInvoicePolicy;
use App\Policies\EmployeeSalaryStructurePolicy;
use App\Policies\DocumentTemplatePolicy;
use App\Policies\NotificationTemplatePolicy;
use App\Policies\ExchangeRatePolicy;
use App\Policies\ExpensePolicy;
use App\Policies\ExpenseCategoryPolicy;
use App\Policies\GoodsReceiptPolicy;
use App\Policies\StockTransactionPolicy;
use App\Policies\InventoryCategoryPolicy;
use App\Policies\InventoryItemPolicy;
use App\Policies\PurchaseOrderPolicy;
use App\Policies\InventoryLotPolicy;
use App\Policies\InventoryItemUnitPolicy;
use App\Policies\InventoryReorderPolicyPolicy;
use App\Policies\FinancialTransferPolicy;
use App\Policies\JournalEntryPolicy;
use App\Policies\LaboratoryServicePolicy;
use App\Policies\StockTransferPolicy;
use App\Policies\SupplierPolicy;
use App\Policies\AccountingPeriodPolicy;
use App\Policies\PayrollPaymentPolicy;
use App\Policies\PayrollPeriodPolicy;
use App\Policies\PayrollBranchAllocationPolicy;
use App\Policies\PayrollPolicy;
use App\Policies\RecurringExpensePolicy;
use App\Policies\LegalEntityTaxRegistrationPolicy;
use App\Services\Access\BranchMembershipAccess;
use App\Services\Patients\PatientNavigation;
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
        $finance = null;
        $patients = function () use ($request): ?array {
            static $navigation;

            return $navigation ??= app(PatientNavigation::class)->sidebar($request);
        };
        $financeLinks = function () use ($request, &$finance): array {
            return $finance ??= $this->financeLinks($request);
        };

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
                'viewAdministrativeAreas' => fn (): bool => $request->user()?->can('platform.administrative_areas.view') ?? false,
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
                'viewToothStatusCodes' => fn (): bool => $request->user()?->can(Permission::VIEW_TOOTH_STATUS_CODES) ?? false,
                'viewDiagnosisCodes' => fn (): bool => $request->user()?->can(Permission::VIEW_DIAGNOSIS_CODES) ?? false,
                'viewFindingCodes' => fn (): bool => $request->user()?->can(Permission::VIEW_FINDING_CODES) ?? false,
                'viewMedicalConditions' => fn (): bool => $request->user()?->can(Permission::VIEW_MEDICAL_CONDITIONS) ?? false,
                'viewGenders' => fn (): bool => $request->user()?->can(Permission::VIEW_GENDERS) ?? false,
                'viewDepartments' => fn (): bool => $request->user()?->can(Permission::VIEW_DEPARTMENTS) ?? false,
                'viewClinicUsers' => fn (): bool => $request->user()?->can(Permission::VIEW_CLINIC_USERS) ?? false,
                'viewEmployees' => fn (): bool => $request->user()?->can(Permission::VIEW_EMPLOYEES) ?? false,
                'viewEmployeeAssignments' => fn (): bool => $request->user()?->can(Permission::VIEW_EMPLOYEE_ASSIGNMENTS) ?? false,
                'viewDentists' => fn (): bool => $request->user()?->can(Permission::VIEW_DENTISTS) ?? false,
                'viewDentistAssignments' => fn (): bool => $request->user()?->can(Permission::VIEW_DENTIST_ASSIGNMENTS) ?? false,
                'viewDentistSpecialties' => fn (): bool => $request->user()?->can(Permission::VIEW_DENTIST_SPECIALTIES) ?? false,
                'manageDentistSpecialties' => fn (): bool => $request->user()?->can(Permission::MANAGE_DENTIST_SPECIALTIES) ?? false,
                'viewDentistServiceCompetencies' => fn (): bool => $request->user()?->can(Permission::VIEW_DENTIST_SERVICE_COMPETENCIES) ?? false,
                'manageDentistServiceCompetencies' => fn (): bool => $request->user()?->can(Permission::MANAGE_DENTIST_SERVICE_COMPETENCIES) ?? false,
                'viewDepartmentTranslations' => fn (): bool => $request->user()?->can(Permission::VIEW_DEPARTMENT_TRANSLATIONS) ?? false,
                'viewPositionTranslations' => fn (): bool => $request->user()?->can(Permission::VIEW_POSITION_TRANSLATIONS) ?? false,
                'viewClinics' => fn (): bool => $request->user()?->can(Permission::VIEW_CLINICS) ?? false,
                'viewClinicSettings' => fn (): bool => $request->user()?->can(Permission::VIEW_CLINIC_SETTINGS) ?? false,
                'viewClinicAddresses' => fn (): bool => $request->user()?->can(Permission::VIEW_CLINIC_ADDRESSES) ?? false,
                'viewBranchAddresses' => fn (): bool => $request->user()?->can(Permission::VIEW_BRANCH_ADDRESSES) ?? false,
                'viewBranchAddressesScoped' => fn (): bool => $this->hasBranchPermission($request, Permission::VIEW_BRANCH_ADDRESSES_SCOPED),
                'viewBranchContacts' => fn (): bool => $request->user()?->can(Permission::VIEW_BRANCH_CONTACTS) ?? false,
                'viewBranchSupportedLocales' => fn (): bool => $request->user()?->can(Permission::VIEW_BRANCH_SUPPORTED_LOCALES) ?? false,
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
                'viewToothNumbering' => fn (): bool => $request->user()?->can(Permission::VIEW_TOOTH_NUMBERING) ?? false,
                'viewToothSurfaces' => fn (): bool => $request->user()?->can(Permission::VIEW_TOOTH_SURFACES) ?? false,
                'viewTeeth' => fn (): bool => $request->user()?->can(Permission::VIEW_TEETH) ?? false,
                'manageClinics' => fn (): bool => $request->user()?->can(Permission::MANAGE_CLINICS) ?? false,
                'manageTutorials' => fn (): bool => app(\App\Policies\TutorialStepPolicy::class)->allows($request->user(), 'view'),
                'viewTutorialProgress' => fn (): bool => app(\App\Policies\TutorialProgressPolicy::class)->allows($request->user(), 'view'),
                'manageUserRoles' => fn (): bool => $request->user()?->can(Permission::MANAGE_USER_ROLES) ?? false,
                'viewAuditLogs' => fn (): bool => $request->user()?->can(Permission::VIEW_AUDIT_LOGS) ?? false,
                'manageRolePermissions' => fn (): bool => $request->user()?->can('platform.role-permissions.manage') ?? false,
                'clinicDashboard' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_CLINIC_DASHBOARD),
                'clinicBranchDashboard' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_CLINIC_BRANCH_DASHBOARD),
                'clinicUsersView' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_CLINIC_USERS_SCOPED),
                'clinicUsersCreate' => fn (): bool => $this->hasClinicPermission($request, Permission::CREATE_CLINIC_USERS_SCOPED),
                'clinicBranchesView' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_CLINIC_BRANCHES_SCOPED),
                'clinicMembershipsView' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_CLINIC_MEMBERSHIPS_SCOPED),
                'clinicMembershipsManage' => fn (): bool => $this->hasClinicPermission($request, Permission::MANAGE_CLINIC_MEMBERSHIPS_SCOPED),
                'clinicMembershipRolesManage' => fn (): bool => $this->hasClinicPermission($request, Permission::MANAGE_CLINIC_MEMBERSHIP_ROLES_SCOPED),
                'clinicPatientsView' => fn (): bool => $patients() !== null,
                'clinicRoomsView' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_CLINIC_ROOMS),
                'dentistSchedulesView' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_DENTIST_SCHEDULES),
                'appointmentsView' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_APPOINTMENTS),
                'documentNumberingPoliciesView' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_DOCUMENT_NUMBERING_POLICIES),
                'appointmentEventsView' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_APPOINTMENT_EVENTS),
                'viewPaymentMethods' => fn (): bool => $request->user()?->can(Permission::VIEW_PAYMENT_METHODS) ?? false,
                'viewCountryLocales' => fn (): bool => $request->user()?->can(Permission::VIEW_COUNTRY_LOCALES) ?? false,
                'viewIdentityDocumentTypes' => fn (): bool => $request->user()?->can(Permission::VIEW_IDENTITY_DOCUMENT_TYPES) ?? false,
                'viewPublicHolidays' => fn (): bool => $request->user()?->can(Permission::VIEW_PUBLIC_HOLIDAYS) ?? false,
                'viewExchangeRates' => fn (): bool => $request->user()?->can(Permission::VIEW_EXCHANGE_RATES) ?? false,
                'viewSpecialties' => fn (): bool => $request->user()?->can(Permission::VIEW_SPECIALTIES) ?? false,
                'viewMedicines' => fn (): bool => $request->user()?->can(Permission::VIEW_MEDICINES) ?? false,
                'viewIngredients' => fn (): bool => $request->user()?->can(Permission::VIEW_INGREDIENTS) ?? false,
                'viewMedicineIngredients' => fn (): bool => $request->user() && app(\App\Policies\MedicineIngredientPolicy::class)->allows($request->user(), 'view'),
                'viewMeasurementUnits' => fn (): bool => $request->user()?->can(Permission::VIEW_MEASUREMENT_UNITS) ?? false,
                'financialAccountsView' => fn (): bool => isset($financeLinks()['accounts']),
                'clinicGendersView' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_BRANCH_GENDERS),
                'clinicSettingsView' => fn (): bool => $this->hasClinicPermission($request, Permission::VIEW_CLINIC_SETTINGS_SCOPED),
                'clinicSettingsManage' => fn (): bool => $this->hasClinicPermission($request, Permission::UPDATE_CLINIC_SETTINGS_SCOPED),
            ],
            'examinationsUrl' => fn (): ?string => $this->clinicalUrl($request, Permission::VIEW_EXAMINATIONS, 'clinic.examinations.index'),
            'prescriptionsUrl' => fn (): ?string => $this->clinicalUrl($request, Permission::VIEW_PRESCRIPTIONS, 'clinic.prescriptions.index'),
            'medicinesUrl' => fn (): ?string => $this->clinicalUrl($request, Permission::VIEW_BRANCH_MEDICINES, 'clinic.medicines.index'),
            'ingredientsUrl' => fn (): ?string => $this->clinicalUrl($request, Permission::VIEW_BRANCH_INGREDIENTS, 'clinic.ingredients.index'),
            'medicineIngredientsUrl' => fn (): ?string => $this->clinicalUrl($request, Permission::VIEW_BRANCH_MEDICINE_INGREDIENTS, 'clinic.medicine-ingredients.index'),
            'notificationDeliveriesUrl' => fn (): ?string => $this->clinicalUrl($request, Permission::VIEW_NOTIFICATION_DELIVERIES, 'clinic.notification-deliveries.index'),
            'dentalFindingsUrl' => fn (): ?string => $this->dentalFindingsUrl($request),
            'diagnosesUrl' => fn (): ?string => $this->diagnosesUrl($request),
            'treatmentPlansUrl' => fn (): ?string => $this->treatmentPlansUrl($request),
            'treatmentSessionsUrl' => fn (): ?string => $this->treatmentSessionsUrl($request),
            'laboratoryCasesUrl' => fn (): ?string => $this->laboratoryCasesUrl($request),
            'paymentMethodsUrl' => fn (): ?string => $financeLinks()['methods'] ?? null,
            'financialAccountsUrl' => fn (): ?string => $financeLinks()['accounts'] ?? null,
            'patientNavigation' => $patients,
            'patientPaymentsUrl' => fn (): ?string => $financeLinks()['payments'] ?? null,
            'doctorCommissionsUrl' => fn (): ?string => $financeLinks()['commissions'] ?? null,
            'paymentAllocationsUrl' => fn (): ?string => $financeLinks()['allocations'] ?? null,
            'invoicesUrl' => fn (): ?string => $financeLinks()['invoices'] ?? null,
            'patientCreditNotesUrl' => fn (): ?string => $financeLinks()['creditNotes'] ?? null,
            'patientRefundsUrl' => fn (): ?string => $financeLinks()['refunds'] ?? null,
            'appointmentHoldsUrl' => fn (): ?string => $this->appointmentHoldsUrl($request),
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
                    'salaryStructures' => app(EmployeeSalaryStructurePolicy::class)->abilities($user, $clinic)['view'],
                    'expenseCategories' => app(ExpenseCategoryPolicy::class)->allows($user, $clinic, 'view'),
                    'inventoryCategories' => app(InventoryCategoryPolicy::class)->allows($user, $clinic, 'view'),
                    'inventoryItems' => app(InventoryItemPolicy::class)->allows($user, $clinic, 'view'),
                    'inventoryLots' => app(InventoryLotPolicy::class)->access($user, $clinic)['view'] !== [],
                    'inventoryItemUnits' => app(InventoryItemUnitPolicy::class)->allows($user, $clinic, 'view'),
                    'inventoryReorderPolicies' => app(InventoryReorderPolicyPolicy::class)->abilities($user, $clinic, $branch)['view'],
                    'suppliers' => app(SupplierPolicy::class)->allows($user, $clinic, 'view'),
                    'dentalLaboratories' => app(DentalLaboratoryPolicy::class)->allows($user, $clinic, 'view'),
                    'laboratoryInvoices' => app(LaboratoryInvoicePolicy::class)->allows($user, $clinic, 'view'),
                    'supplierInvoices' => app(SupplierInvoicePolicy::class)->allows($user, $clinic, 'view'),
                    'laboratoryServices' => app(LaboratoryServicePolicy::class)->allows($user, $clinic, 'view'),
                    'purchaseOrders' => app(PurchaseOrderPolicy::class)->abilities($user, $clinic, $branch)['view'],
                    'goodsReceipts' => app(GoodsReceiptPolicy::class)->abilities($user, $clinic, $branch)['view'],
                    'stockTransactions' => app(StockTransactionPolicy::class)->abilities($user, $clinic, $branch)['view'],
                    'stockLocations' => in_array(Permission::VIEW_STOCK_LOCATIONS, app(BranchMembershipAccess::class)->permissions($user, $branch), true),
                    'stockTransfers' => app(StockTransferPolicy::class)->abilities($user, $clinic, $branch)['view'],
                    'accountingPeriods' => app(AccountingPeriodPolicy::class)->allows($user, $clinic, 'view'),
                    'payrollPeriods' => app(PayrollPeriodPolicy::class)->allows($user, $clinic, 'view'),
                    'payrolls' => app(PayrollPolicy::class)->allows($user, $clinic, 'view'),
                    'doctorContracts' => app(\App\Services\Finance\DoctorCompensationContracts::class)->allows($user, $clinic),
                    'payrollPayments' => app(PayrollPaymentPolicy::class)->allows($user, $clinic, 'view'),
                    'expenses' => app(ExpensePolicy::class)->access($user, $clinic)['view'] !== [],
                    'recurringExpenses' => app(RecurringExpensePolicy::class)->allows($user, $clinic, 'view'),
                    'expenseAllocations' => app(ExpensePolicy::class)->access($user, $clinic)['allocations'] !== [],
                    'payrollAllocations' => app(PayrollBranchAllocationPolicy::class)->allows($user, $clinic, 'view'),
                    'exchangeRates' => app(ExchangeRatePolicy::class)->canViewClinic($user, $clinic),
                    'financialTransfers' => app(FinancialTransferPolicy::class)->allows($user, $clinic, 'view'),
                    'journalEntries' => app(JournalEntryPolicy::class)->allows($user, $clinic, 'view'),
                    'documentTemplates' => app(DocumentTemplatePolicy::class)->allows($user, $clinic, 'view'),
                    'auditLogs' => in_array(Permission::VIEW_CLINIC_AUDIT_LOGS, app(BranchMembershipAccess::class)->permissions($user, $branch), true),
                    'notificationTemplates' => app(NotificationTemplatePolicy::class)->allows($user, $clinic, 'view'),
                    'uiTranslations' => app(ClinicUiTranslationOverridePolicy::class)->abilities($user, $clinic)['view'],
                    'taxRegistrations' => app(LegalEntityTaxRegistrationPolicy::class)->abilities($user, $clinic)['view'],
                    'medicalConditions' => in_array(Permission::VIEW_BRANCH_MEDICAL_CONDITIONS, app(BranchMembershipAccess::class)->permissions($user, $branch), true),
                    'branch_id' => $branch->id, 'branch_code' => $branch->code];
            },
            'localeManagementUrl' => fn (): ?string => $this->localeManagementUrl($request),
            'branchAddressesUrl' => fn (): ?string => $this->branchAddressesUrl($request),
            'branchContactsUrl' => fn (): ?string => $this->branchContactsUrl($request),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    private function clinicalUrl(Request $request, string $permission, string $route): ?string
    {
        $user = $request->user();
        if (! $user || $user->scope !== 'clinic' || ! $user->is_active) {
            return null;
        }
        $current = $request->route('branch');
        $branches = ClinicBranch::whereHas('memberships', fn ($query) => $query->where('user_id', $user->id)
            ->where('status', 'active'))->orderByDesc('is_main_branch')->orderBy('id')->get();
        $access = app(BranchMembershipAccess::class);
        foreach ($branches->sortByDesc(fn ($branch) => $current instanceof ClinicBranch && $current->is($branch)) as $branch) {
            $required = match ($permission) {
                Permission::VIEW_BRANCH_MEDICINE_INGREDIENTS => [$permission, Permission::VIEW_BRANCH_MEDICINES, Permission::VIEW_BRANCH_INGREDIENTS],
                Permission::VIEW_BRANCH_MEDICINES, Permission::VIEW_BRANCH_INGREDIENTS => [$permission],
                default => [Permission::VIEW_PATIENTS, $permission],
            };
            if (array_diff($required, $access->permissions($user, $branch)) === []) {
                return route($route, [$branch->clinic_id, $branch->id], false);
            }
        }

        return null;
    }

    private function dentalFindingsUrl(Request $request): ?string
    {
        $user = $request->user();
        if (! $user || $user->scope !== 'clinic' || ! $user->is_active) {
            return null;
        }
        $current = $request->route('branch');
        $branches = ClinicBranch::whereHas('memberships', fn ($query) => $query->where('user_id', $user->id)
            ->where('status', 'active'))->orderByDesc('is_main_branch')->orderBy('id')->get();
        $access = app(BranchMembershipAccess::class);
        foreach ($branches->sortByDesc(fn ($branch) => $current instanceof ClinicBranch && $current->is($branch)) as $branch) {
            if (array_diff([Permission::VIEW_PATIENTS, Permission::VIEW_EXAMINATIONS, Permission::VIEW_DENTAL_FINDINGS], $access->permissions($user, $branch)) === []) {
                return route('clinic.dental_findings.index', [$branch->clinic_id, $branch->id], false);
            }
        }

        return null;
    }

    private function diagnosesUrl(Request $request): ?string
    {
        $user = $request->user();
        if (! $user || $user->scope !== 'clinic' || ! $user->is_active) {
            return null;
        }
        $current = $request->route('branch');
        $branches = ClinicBranch::whereHas('memberships', fn ($query) => $query->where('user_id', $user->id)
            ->where('status', 'active'))->orderByDesc('is_main_branch')->orderBy('id')->get();
        $access = app(BranchMembershipAccess::class);
        foreach ($branches->sortByDesc(fn ($branch) => $current instanceof ClinicBranch && $current->is($branch)) as $branch) {
            if (array_diff([Permission::VIEW_PATIENTS, Permission::VIEW_DIAGNOSES], $access->permissions($user, $branch)) === []) {
                return route('clinic.diagnoses.index', [$branch->clinic_id, $branch->id], false);
            }
        }

        return null;
    }

    private function treatmentPlansUrl(Request $request): ?string
    {
        $user = $request->user();
        if (! $user || $user->scope !== 'clinic' || ! $user->is_active) {
            return null;
        }
        $current = $request->route('branch');
        $branches = ClinicBranch::whereHas('memberships', fn ($query) => $query->where('user_id', $user->id)
            ->where('status', 'active'))->orderByDesc('is_main_branch')->orderBy('id')->get();
        $access = app(BranchMembershipAccess::class);
        foreach ($branches->sortByDesc(fn ($branch) => $current instanceof ClinicBranch && $current->is($branch)) as $branch) {
            if (array_diff([Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_PLANS], $access->permissions($user, $branch)) === []) {
                return route('clinic.treatment_plans.index', [$branch->clinic_id, $branch->id], false);
            }
        }

        return null;
    }

    private function treatmentSessionsUrl(Request $request): ?string
    {
        $user = $request->user();
        if (! $user || $user->scope !== 'clinic' || ! $user->is_active) {
            return null;
        }
        $current = $request->route('branch');
        $branches = ClinicBranch::whereHas('memberships', fn ($query) => $query->where('user_id', $user->id)
            ->where('status', 'active'))->orderByDesc('is_main_branch')->orderBy('id')->get();
        $access = app(BranchMembershipAccess::class);
        foreach ($branches->sortByDesc(fn ($branch) => $current instanceof ClinicBranch && $current->is($branch)) as $branch) {
            if (array_diff([Permission::VIEW_PATIENTS, Permission::VIEW_TREATMENT_SESSIONS], $access->permissions($user, $branch)) === []) {
                return route('clinic.treatment_sessions.index', [$branch->clinic_id, $branch->id], false);
            }
        }

        return null;
    }

    private function laboratoryCasesUrl(Request $request): ?string
    {
        $user = $request->user();
        if (! $user || $user->scope !== 'clinic' || ! $user->is_active) {
            return null;
        }
        $current = $request->route('branch');
        $branches = ClinicBranch::whereHas('memberships', fn ($query) => $query->where('user_id', $user->id)
            ->where('status', 'active'))->orderByDesc('is_main_branch')->orderBy('id')->get();
        $access = app(BranchMembershipAccess::class);
        foreach ($branches->sortByDesc(fn ($branch) => $current instanceof ClinicBranch && $current->is($branch)) as $branch) {
            if (array_diff([Permission::VIEW_PATIENTS, Permission::VIEW_LABORATORY_CASES], $access->permissions($user, $branch)) === []) {
                return route('clinic.laboratory-cases.index', [$branch->clinic_id, $branch->id], false);
            }
        }

        return null;
    }

    /** @return array{accounts?: string, methods?: string, payments?: string, invoices?: string, allocations?: string, commissions?: string, creditNotes?: string, refunds?: string} */
    private function financeLinks(Request $request): array
    {
        $user = $request->user();
        if (! $user || $user->scope !== 'clinic' || ! $user->is_active) {
            return [];
        }

        $current = $request->route('branch');
        $currentId = $current instanceof ClinicBranch ? $current->getKey() : $current;
        $branches = ClinicBranch::whereHas('memberships', fn ($query) => $query->where('user_id', $user->id)
            ->where('status', 'active'))->orderByDesc('is_main_branch')->orderBy('id')->get();
        $access = app(BranchMembershipAccess::class);
        $links = [];
        foreach ($branches->sortByDesc(fn ($branch) => (string) $branch->id === (string) $currentId) as $branch) {
            $permissions = $access->permissions($user, $branch);
            $params = [$branch->clinic_id, $branch->id];
            if (in_array(Permission::VIEW_FINANCIAL_ACCOUNTS, $permissions, true)) {
                $links['accounts'] ??= route('clinic.financial_accounts.index', $params, false);
            }
            if (in_array(Permission::BRANCH_VIEW_PAYMENT_METHODS, $permissions, true)) {
                $links['methods'] ??= route('clinic.payment_methods.catalog', $params, false);
            }
            if (in_array(Permission::VIEW_INVOICES, $permissions, true)) {
                $links['invoices'] ??= route('clinic.invoices.index', $params, false);
            }
            if (in_array(Permission::VIEW_PATIENT_CREDIT_NOTES, $permissions, true)) {
                $links['creditNotes'] ??= route('clinic.patient_credit_notes.index', $params, false);
            }
            if (in_array(Permission::VIEW_PATIENT_REFUNDS, $permissions, true)) {
                $links['refunds'] ??= route('clinic.patient_refunds.index', $params, false);
            }
            if (in_array(Permission::VIEW_PATIENT_PAYMENTS, $permissions, true)) {
                $links['payments'] ??= route('clinic.patient_payments.index', $params, false);
            }
            if (in_array(Permission::VIEW_PAYMENT_ALLOCATIONS, $permissions, true)) {
                $links['allocations'] ??= route('clinic.payment_allocations.index', $params, false);
            }
            if (in_array(Permission::VIEW_DOCTOR_COMMISSION_ENTRIES, $permissions, true)) {
                $links['commissions'] ??= route('clinic.doctor_commission_entries.index', $params, false);
            }
            if (isset($links['commissions'], $links['payments'], $links['accounts'], $links['methods'], $links['invoices'], $links['allocations'], $links['creditNotes'], $links['refunds'])) {
                break;
            }
        }

        return $links;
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

    private function hasBranchPermission(Request $request, string $permission): bool
    {
        return $this->hasClinicPermission($request, $permission);
    }

    private function appointmentHoldsUrl(Request $request): ?string
    {
        $user = $request->user();
        if (! $user || $user->scope !== 'clinic' || ! $user->is_active) {
            return null;
        }
        $current = $request->route('branch');
        $branchId = $current instanceof ClinicBranch ? $current->getKey() : $current;
        $branches = ClinicBranch::query()->whereHas('memberships', fn ($query) => $query
            ->where('user_id', $user->getKey())->where('status', 'active'))
            ->when(is_numeric($branchId), fn ($query) => $query->whereKey((int) $branchId))
            ->orderByDesc('is_main_branch')->orderBy('id')->get();
        $access = app(BranchMembershipAccess::class);
        foreach ($branches as $branch) {
            if (in_array(Permission::VIEW_APPOINTMENT_HOLDS, $access->permissions($user, $branch), true)) {
                return route('clinic.appointment_holds.index', [$branch->clinic_id, $branch->getKey()], false);
            }
        }

        return null;
    }

    private function branchAddressesUrl(Request $request): ?string
    {
        if (! $this->hasBranchPermission($request, Permission::VIEW_BRANCH_ADDRESSES_SCOPED)) {
            return null;
        }

        $branch = $this->sidebarBranch($request);

        return $branch
            ? route('clinic.branches.addresses.index', [$branch->clinic_id, $branch->id], false)
            : null;
    }

    private function branchContactsUrl(Request $request): ?string
    {
        $user = $request->user();
        if (! $user || ! $user->can(Permission::VIEW_BRANCH_CONTACTS)) {
            return null;
        }

        $branch = $this->sidebarBranch($request);

        return $branch
            ? route('platform.tenants.clinics.branches.contacts.index', [$branch->clinic_id, $branch->id], false)
            : null;
    }

    private function sidebarBranch(Request $request): ?ClinicBranch
    {
        $user = $request->user();
        if (! $user || $user->scope !== 'clinic' || ! $user->is_active) {
            return null;
        }

        $current = $request->route('branch');
        $branches = ClinicBranch::query()
            ->whereHas('memberships', fn ($membership) => $membership
                ->where('user_id', $user->id)
                ->where('status', 'active')
                ->whereNull('ends_at'))
            ->orderByDesc('is_main_branch')
            ->orderBy('id')
            ->get();

        foreach ($branches as $branch) {
            if ($current instanceof ClinicBranch && $current->is($branch)) {
                return $branch;
            }
        }

        return $branches->first();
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
