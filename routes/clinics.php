<?php

use App\Http\Controllers\Clinic\Dashboard\ClinicDashboardController;
use App\Http\Controllers\Clinic\Management\ClinicManagementController;
use App\Http\Controllers\Clinic\Management\LegalEntityTaxRegistrationController;
use App\Http\Controllers\Platform\Branches\BranchAddressController;
use App\Http\Controllers\Platform\Branches\BranchClosureController;
use App\Http\Controllers\Platform\Branches\BranchContactController;
use App\Http\Controllers\Platform\Branches\BranchController;
use App\Http\Controllers\Platform\Branches\BranchLicenseController;
use App\Http\Controllers\Platform\Branches\BranchSettingsController;
use App\Http\Controllers\Platform\Branches\BranchSupportedLocaleController;
use App\Http\Controllers\Platform\Branches\BranchTranslationController;
use App\Http\Controllers\Platform\Branches\BranchWorkingHoursController;
use App\Http\Controllers\Platform\Clinics\ClinicAddressController;
use App\Http\Controllers\Platform\Clinics\ClinicContactController;
use App\Http\Controllers\Platform\Clinics\ClinicController;
use App\Http\Controllers\Platform\Clinics\ClinicLicenseController;
use App\Http\Controllers\Platform\Clinics\ClinicSettingsController;
use App\Http\Controllers\Platform\Clinics\ClinicSupportedLocaleController;
use App\Http\Controllers\Platform\Clinics\ClinicTranslationController;
use App\Http\Controllers\Platform\Clinics\ClinicUiTranslationController;
use App\Http\Controllers\Platform\ClinicServices\ClinicServiceController;
use App\Http\Controllers\Platform\ClinicServices\ClinicServicePriceController;
use App\Http\Controllers\Platform\ClinicServices\ClinicServiceTranslationController;
use App\Http\Controllers\Platform\CrossBorderAccess\CrossBorderApprovalController;
use App\Http\Controllers\Platform\Dentists\DentistAssignmentController;
use App\Http\Controllers\Platform\Dentists\DentistController;
use App\Http\Controllers\Platform\Departments\DepartmentController;
use App\Http\Controllers\Platform\Employees\EmployeeAssignmentController;
use App\Http\Controllers\Platform\Employees\EmployeeController;
use App\Http\Controllers\Platform\Employees\HrNameTranslationController;
use App\Http\Controllers\Platform\LegalEntities\ClinicLegalEntityController;
use App\Http\Controllers\Platform\Positions\PositionController;
use App\Http\Controllers\Platform\Roles\BranchRoleController;
use App\Http\Controllers\Platform\Subscriptions\ClinicSubscriptionController;
use App\Http\Controllers\Platform\Subscriptions\SubscriptionEventController;
use App\Http\Controllers\Platform\Subscriptions\SubscriptionPaymentController;
use App\Http\Controllers\Platform\Users\BranchMembershipController;
use App\Http\Controllers\Platform\Users\ClinicUserController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinic')
    ->name('clinic.')
    ->middleware(['auth'])
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+'])
    ->group(function (): void {
        Route::prefix('/{clinic}/ui-translations')
            ->name('ui-translations.')
            ->where(['override' => '[0-9]+'])
            ->middleware('clinic.permission:'.Permission::VIEW_CLINIC_UI_TRANSLATIONS_SCOPED)
            ->group(function (): void {
                Route::get('/', [ClinicUiTranslationController::class, 'index'])->name('index');
                Route::post('/', [ClinicUiTranslationController::class, 'save'])->name('store');
                Route::put('/{override}', [ClinicUiTranslationController::class, 'save'])->name('update');
                Route::patch('/{override}/review', [ClinicUiTranslationController::class, 'review'])->name('review');
                Route::delete('/{override}', [ClinicUiTranslationController::class, 'destroy'])->name('destroy');
                Route::patch('/{override}/restore', [ClinicUiTranslationController::class, 'restore'])->name('restore');
            });

        Route::prefix('/{clinic}/legal-entity-tax-registrations')
            ->name('tax-registrations.')
            ->where(['legalEntity' => '[0-9]+', 'taxRegistration' => '[0-9]+'])
            ->middleware('clinic.permission:'.Permission::VIEW_TAX_REGISTRATIONS_SCOPED)
            ->group(function (): void {
                Route::get('/', [LegalEntityTaxRegistrationController::class, 'index'])->name('index');
                Route::post('/{legalEntity}', [LegalEntityTaxRegistrationController::class, 'store'])->name('store');
                Route::patch('/{legalEntity}/{taxRegistration}/close', [LegalEntityTaxRegistrationController::class, 'close'])->name('close');
            });
        Route::get('/{clinic}/branches', [ClinicManagementController::class, 'branches'])
            ->middleware('clinic.permission:'.Permission::VIEW_CLINIC_BRANCHES_SCOPED)
            ->name('branches.index');
        Route::get('/{clinic}/settings', [ClinicManagementController::class, 'settings'])
            ->middleware('clinic.permission:'.Permission::VIEW_CLINIC_SETTINGS_SCOPED)
            ->name('settings.show');
        Route::put('/{clinic}/settings', [ClinicManagementController::class, 'updateSettings'])
            ->middleware('clinic.permission:'.Permission::UPDATE_CLINIC_SETTINGS_SCOPED)
            ->name('settings.update');
        Route::prefix('/{clinic}/branches/{branch}/memberships')
            ->name('branches.memberships.')
            ->where(['membership' => '[0-9]+'])
            ->scopeBindings()
            ->middleware('clinic.permission:'.Permission::VIEW_CLINIC_MEMBERSHIPS_SCOPED)
            ->group(function (): void {
                Route::get('/', [ClinicManagementController::class, 'memberships'])->name('index');
                Route::prefix('/{membership}/roles')->name('roles.')->group(function (): void {
                    Route::get('/', [ClinicManagementController::class, 'roles'])->name('index');
                    Route::post('/', [ClinicManagementController::class, 'assignRole'])
                        ->middleware('clinic.permission:'.Permission::MANAGE_CLINIC_MEMBERSHIP_ROLES_SCOPED)->name('store');
                    Route::delete('/{role}', [ClinicManagementController::class, 'removeRole'])
                        ->whereNumber('role')
                        ->middleware('clinic.permission:'.Permission::MANAGE_CLINIC_MEMBERSHIP_ROLES_SCOPED)->name('destroy');
                });
                Route::middleware('clinic.permission:'.Permission::MANAGE_CLINIC_MEMBERSHIPS_SCOPED)->group(function (): void {
                    Route::post('/', [ClinicManagementController::class, 'grantMembership'])->name('store');
                    Route::put('/{membership}', [ClinicManagementController::class, 'updateMembership'])->name('update');
                    Route::patch('/{membership}/status', [ClinicManagementController::class, 'changeMembershipStatus'])->name('status');
                });
            });
        Route::get('/{clinic}/dashboard', [ClinicDashboardController::class, 'clinic'])
            ->middleware(['clinic.permission:'.Permission::VIEW_CLINIC_DASHBOARD, 'cache.headers:private;no_store'])
            ->name('dashboard');
        Route::get('/{clinic}/users', [ClinicUserController::class, 'clinicIndex'])
            ->middleware('clinic.permission:'.Permission::VIEW_CLINIC_USERS_SCOPED)
            ->name('users.index');
        Route::get('/{clinic}/users/{account}', [ClinicUserController::class, 'clinicShow'])
            ->whereNumber('account')
            ->middleware('clinic.permission:'.Permission::VIEW_CLINIC_USERS_SCOPED)
            ->name('users.show');
        Route::post('/{clinic}/users', [ClinicUserController::class, 'clinicStore'])
            ->middleware('clinic.permission:'.Permission::CREATE_CLINIC_USERS_SCOPED)
            ->name('users.store');
        Route::put('/{clinic}/users/{account}', [ClinicUserController::class, 'clinicUpdate'])
            ->whereNumber('account')
            ->middleware('clinic.permission:'.Permission::UPDATE_CLINIC_USERS_SCOPED)
            ->name('users.update');
        Route::patch('/{clinic}/users/{account}/status', [ClinicUserController::class, 'clinicStatus'])
            ->whereNumber('account')
            ->middleware('clinic.permission:'.Permission::UPDATE_CLINIC_USER_STATUS_SCOPED)
            ->name('users.status');
        Route::get('/{clinic}/branches/{branch}/dashboard', [ClinicDashboardController::class, 'branch'])
            ->middleware(['branch.permission:'.Permission::VIEW_CLINIC_BRANCH_DASHBOARD, 'cache.headers:private;no_store'])
            ->name('branches.dashboard');
        Route::get('/{clinic}/branches/{branch}/users', [ClinicUserController::class, 'branchIndex'])
            ->middleware('branch.permission:'.Permission::VIEW_CLINIC_USERS_SCOPED)
            ->name('branches.users.index');
        Route::get('/{clinic}/branches/{branch}/users/{account}', [ClinicUserController::class, 'branchShow'])
            ->whereNumber('account')
            ->middleware('branch.permission:'.Permission::VIEW_CLINIC_USERS_SCOPED)
            ->name('branches.users.show');
        Route::prefix('/{clinic}/branches/{branch}/addresses')
            ->name('branches.addresses.')
            ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'address' => '[0-9]+'])
            ->scopeBindings()
            ->middleware('branch.permission:'.Permission::VIEW_BRANCH_ADDRESSES_SCOPED)
            ->group(function (): void {
                Route::get('/', [BranchAddressController::class, 'index'])->name('index');
                Route::middleware('branch.permission:'.Permission::MANAGE_BRANCH_ADDRESSES_SCOPED)->group(function (): void {
                    Route::post('/', [BranchAddressController::class, 'store'])->name('store');
                    Route::put('/{address}', [BranchAddressController::class, 'update'])->name('update');
                    Route::delete('/{address}', [BranchAddressController::class, 'destroy'])->name('destroy');
                    Route::post('/{address}/restore', [BranchAddressController::class, 'restore'])->name('restore');
                });
            });
        Route::prefix('/{clinic}/branches/{branch}/licenses')
            ->name('branches.licenses.')
            ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'license' => '[0-9]+'])
            ->scopeBindings()
            ->middleware('branch.permission:'.Permission::VIEW_BRANCH_LICENSES_SCOPED)
            ->group(function (): void {
                Route::get('/', [BranchLicenseController::class, 'index'])->name('index');
                Route::middleware('branch.permission:'.Permission::MANAGE_BRANCH_LICENSES_SCOPED)->group(function (): void {
                    Route::post('/', [BranchLicenseController::class, 'store'])->name('store');
                    Route::put('/{license}', [BranchLicenseController::class, 'update'])->name('update');
                    Route::delete('/{license}', [BranchLicenseController::class, 'destroy'])->name('destroy');
                    Route::post('/{license}/restore', [BranchLicenseController::class, 'restore'])->name('restore');
                });
                Route::patch('/{license}/decision', [BranchLicenseController::class, 'decide'])
                    ->middleware('branch.permission:'.Permission::VERIFY_BRANCH_LICENSES_SCOPED)->name('decide');
            });
    });

Route::prefix('platform/tenants/clinic-contacts')
    ->name('platform.tenants.clinic-contacts.')
    ->middleware(['auth', 'can:'.Permission::VIEW_CLINIC_CONTACTS])
    ->scopeBindings()
    ->group(function () {
        Route::get('/', [ClinicContactController::class, 'index'])->name('index');
        Route::middleware('can:'.Permission::MANAGE_CLINIC_CONTACTS)->group(function () {
            Route::post('/{clinic}', [ClinicContactController::class, 'store'])->whereNumber('clinic')->name('store');
            Route::put('/{clinic}/{contact}', [ClinicContactController::class, 'update'])
                ->whereNumber(['clinic', 'contact'])->name('update');
            Route::delete('/{clinic}/{contact}', [ClinicContactController::class, 'destroy'])
                ->whereNumber(['clinic', 'contact'])->name('destroy');
        });
    });

// T01.04 Clinic addresses. Viewing needs platform.clinic_addresses.view and changes need
// platform.clinic_addresses.manage. There is deliberately no delete route.
Route::prefix('platform/tenants/clinic-addresses')
    ->name('platform.tenants.clinic-addresses.')
    ->middleware(['auth', 'can:'.Permission::VIEW_CLINIC_ADDRESSES])
    ->scopeBindings()
    ->group(function () {
        Route::get('/', [ClinicAddressController::class, 'index'])->name('index');
        Route::get('/areas', [ClinicAddressController::class, 'areas'])->name('areas');
        Route::middleware('can:'.Permission::MANAGE_CLINIC_ADDRESSES)->group(function () {
            Route::post('/{clinic}', [ClinicAddressController::class, 'store'])->whereNumber('clinic')->name('store');
            Route::put('/{clinic}/{address}', [ClinicAddressController::class, 'update'])
                ->whereNumber(['clinic', 'address'])->name('update');
        });
    });

// T01.06 Clinic licenses. Viewing, editing pending licenses and verifying use separate
// permissions. There is deliberately no delete route.
Route::prefix('platform/tenants/clinic-licenses')
    ->name('platform.tenants.clinic-licenses.')
    ->middleware(['auth', 'can:'.Permission::VIEW_CLINIC_LICENSES])
    ->scopeBindings()
    ->group(function () {
        Route::get('/', [ClinicLicenseController::class, 'index'])->name('index');
        Route::middleware('can:'.Permission::MANAGE_CLINIC_LICENSES)->group(function () {
            Route::post('/{clinic}', [ClinicLicenseController::class, 'store'])->whereNumber('clinic')->name('store');
            Route::put('/{clinic}/{license}', [ClinicLicenseController::class, 'update'])
                ->whereNumber(['clinic', 'license'])->name('update');
        });
        Route::middleware('can:'.Permission::VERIFY_CLINIC_LICENSES)->group(function () {
            Route::patch('/{clinic}/{license}/verify', [ClinicLicenseController::class, 'verify'])
                ->whereNumber(['clinic', 'license'])->name('verify');
            Route::patch('/{clinic}/{license}/reject', [ClinicLicenseController::class, 'reject'])
                ->whereNumber(['clinic', 'license'])->name('reject');
        });
    });

Route::prefix('platform/tenants/clinic-legal-entities')
    ->name('platform.tenants.clinic-legal-entities.')
    ->middleware(['auth', 'can:'.Permission::VIEW_CLINIC_LEGAL_ENTITIES])
    ->scopeBindings()
    ->group(function () {
        Route::get('/', [ClinicLegalEntityController::class, 'index'])->name('index');
        Route::middleware('can:'.Permission::MANAGE_CLINIC_LEGAL_ENTITIES)->group(function () {
            Route::post('/{clinic}', [ClinicLegalEntityController::class, 'store'])->whereNumber('clinic')->name('store');
            Route::put('/{clinic}/{legalEntity}', [ClinicLegalEntityController::class, 'update'])
                ->whereNumber(['clinic', 'legalEntity'])->name('update');
            Route::patch('/{clinic}/{legalEntity}/register', [ClinicLegalEntityController::class, 'register'])
                ->whereNumber(['clinic', 'legalEntity'])->name('register');
            Route::patch('/{clinic}/{legalEntity}/retire', [ClinicLegalEntityController::class, 'retire'])
                ->whereNumber(['clinic', 'legalEntity'])->name('retire');
        });
    });

// T05.01 sidebar entry: departments of all clinics. Changes happen on each clinic's own page.
Route::get('platform/tenants/departments', [DepartmentController::class, 'all'])
    ->middleware(['auth', 'can:'.Permission::VIEW_DEPARTMENTS])
    ->name('platform.tenants.departments.index');

// Table 45 sidebar entry: services of all clinics. Changes happen on each clinic's own page.
Route::get('platform/tenants/clinic-services', [ClinicServiceController::class, 'all'])
    ->middleware(['auth', 'can:'.Permission::VIEW_CLINIC_SERVICES])
    ->name('platform.tenants.clinic-services.index');

// Clinic user accounts. Deactivated, never deleted from here.
Route::prefix('platform/tenants/clinic-users')
    ->name('platform.tenants.clinic-users.')
    ->where(['account' => '[0-9]+'])
    ->middleware(['auth', 'can:'.Permission::VIEW_CLINIC_USERS])
    ->group(function () {
        Route::get('/', [ClinicUserController::class, 'index'])->name('index');
        Route::get('/{account}/details', [ClinicUserController::class, 'show'])->whereNumber('account')->name('show');
        Route::middleware('can:'.Permission::MANAGE_CLINIC_USERS)->group(function () {
            Route::post('/', [ClinicUserController::class, 'store'])->name('store');
            Route::put('/{account}', [ClinicUserController::class, 'update'])->name('update');
            Route::patch('/{account}/status', [ClinicUserController::class, 'status'])->name('status');
            Route::post('/{account}/temporary-password', [ClinicUserController::class, 'temporaryPassword'])->name('temporary-password');
        });
    });

// T05.03 and T05.07 sidebar entries across all clinics, and each clinic's own pages. No delete routes.
Route::get('platform/tenants/employees', [EmployeeController::class, 'all'])
    ->middleware(['auth', 'can:'.Permission::VIEW_EMPLOYEES])
    ->name('platform.tenants.employees.index');
Route::get('platform/tenants/employee-assignments', [EmployeeAssignmentController::class, 'all'])
    ->middleware(['auth', 'can:'.Permission::VIEW_EMPLOYEE_ASSIGNMENTS])
    ->name('platform.tenants.employee-assignments.index');
Route::prefix('platform/tenants/clinics/{clinic}/employees')
    ->name('platform.tenants.clinics.employees.')
    ->where(['clinic' => '[0-9]+', 'employee' => '[0-9]+', 'assignment' => '[0-9]+'])
    ->middleware(['auth', 'can:'.Permission::VIEW_EMPLOYEES])
    ->group(function () {
        Route::get('/', [EmployeeController::class, 'index'])->name('index');
        Route::middleware('can:'.Permission::MANAGE_EMPLOYEES)->group(function () {
            Route::post('/', [EmployeeController::class, 'store'])->name('store');
            Route::put('/{employee}', [EmployeeController::class, 'update'])->name('update');
        });
        Route::prefix('/{employee}/assignments')->name('assignments.')
            ->middleware('can:'.Permission::VIEW_EMPLOYEE_ASSIGNMENTS)
            ->group(function () {
                Route::get('/', [EmployeeAssignmentController::class, 'index'])->name('index');
                Route::middleware('can:'.Permission::MANAGE_EMPLOYEE_ASSIGNMENTS)->group(function () {
                    Route::post('/', [EmployeeAssignmentController::class, 'store'])->name('store');
                    Route::put('/{assignment}', [EmployeeAssignmentController::class, 'update'])->name('update');
                    Route::patch('/{assignment}/end', [EmployeeAssignmentController::class, 'end'])->name('end');
                    Route::patch('/{assignment}/cancel', [EmployeeAssignmentController::class, 'cancel'])->name('cancel');
                });
            });
    });

// T05.05 and T05.08 sidebar entries across all clinics, and each clinic's own pages. No delete routes.
Route::get('platform/tenants/dentists', [DentistController::class, 'all'])
    ->middleware(['auth', 'can:'.Permission::VIEW_DENTISTS])
    ->name('platform.tenants.dentists.index');
Route::get('platform/tenants/dentist-assignments', [DentistAssignmentController::class, 'all'])
    ->middleware(['auth', 'can:'.Permission::VIEW_DENTIST_ASSIGNMENTS])
    ->name('platform.tenants.dentist-assignments.index');
Route::prefix('platform/tenants/clinics/{clinic}/dentists')
    ->name('platform.tenants.clinics.dentists.')
    ->where(['clinic' => '[0-9]+', 'dentist' => '[0-9]+', 'assignment' => '[0-9]+'])
    ->middleware(['auth', 'can:'.Permission::VIEW_DENTISTS])
    ->group(function () {
        Route::get('/', [DentistController::class, 'index'])->name('index');
        Route::middleware('can:'.Permission::MANAGE_DENTISTS)->group(function () {
            Route::post('/', [DentistController::class, 'store'])->name('store');
            Route::put('/{dentist}', [DentistController::class, 'update'])->name('update');
        });
        Route::prefix('/{dentist}/assignments')->name('assignments.')
            ->middleware('can:'.Permission::VIEW_DENTIST_ASSIGNMENTS)
            ->group(function () {
                Route::get('/', [DentistAssignmentController::class, 'index'])->name('index');
                Route::middleware('can:'.Permission::MANAGE_DENTIST_ASSIGNMENTS)->group(function () {
                    Route::post('/', [DentistAssignmentController::class, 'store'])->name('store');
                    Route::put('/{assignment}', [DentistAssignmentController::class, 'update'])->name('update');
                    Route::patch('/{assignment}/end', [DentistAssignmentController::class, 'end'])->name('end');
                    Route::patch('/{assignment}/cancel', [DentistAssignmentController::class, 'cancel'])->name('cancel');
                });
            });
    });

// T05.09 and T05.10 translated department names and position titles: one row per language.
foreach ([
    ['departments/{department}/translations', 'departments.translations.', Permission::VIEW_DEPARTMENT_TRANSLATIONS, Permission::MANAGE_DEPARTMENT_TRANSLATIONS],
    ['departments/{department}/positions/{position}/translations', 'departments.positions.translations.', Permission::VIEW_POSITION_TRANSLATIONS, Permission::MANAGE_POSITION_TRANSLATIONS],
] as [$path, $name, $view, $manage]) {
    Route::prefix('platform/tenants/clinics/{clinic}/'.$path)
        ->name('platform.tenants.clinics.'.$name)
        ->where(['clinic' => '[0-9]+', 'department' => '[0-9]+', 'position' => '[0-9]+', 'locale' => '[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*'])
        ->middleware(['auth', 'can:'.$view])
        ->group(function () use ($manage) {
            Route::get('/', [HrNameTranslationController::class, 'index'])->name('index');
            Route::middleware('can:'.$manage)->group(function () {
                Route::put('/{locale}', [HrNameTranslationController::class, 'update'])->name('update');
                Route::delete('/{locale}', [HrNameTranslationController::class, 'destroy'])->name('destroy');
            });
        });
}

Route::prefix('platform/tenants/clinic-settings')
    ->name('platform.tenants.clinic-settings.')
    ->middleware(['auth', 'can:'.Permission::VIEW_CLINIC_SETTINGS])
    ->group(function () {
        Route::get('/', [ClinicSettingsController::class, 'index'])->name('index');
        Route::get('/{clinic}', [ClinicSettingsController::class, 'show'])->whereNumber('clinic')->name('show');
        Route::put('/{clinic}', [ClinicSettingsController::class, 'update'])->whereNumber('clinic')
            ->middleware('can:'.Permission::MANAGE_CLINIC_SETTINGS)->name('update');
    });

// P05.01 Clinics. Viewing and exporting need platform.clinics.view; changes need
// platform.clinics.manage. There is deliberately no delete route: clinics are closed instead.
Route::prefix('platform/tenants/clinics')
    ->name('platform.tenants.clinics.')
    ->middleware(['auth'])
    ->group(function () {
        Route::prefix('/{clinic}/subscriptions/{term}/payments')->name('subscriptions.payments.')
            ->where(['clinic' => '[0-9]+', 'term' => '[0-9]+', 'payment' => '[0-9]+'])
            ->middleware(['can:'.Permission::VIEW_CLINIC_SUBSCRIPTIONS, 'can:'.Permission::VIEW_SUBSCRIPTION_PAYMENTS, 'cache.headers:private;no_store'])
            ->controller(SubscriptionPaymentController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::patch('/{payment}/confirm', 'confirm')->name('confirm');
                Route::patch('/{payment}/fail', 'fail')->name('fail');
                Route::patch('/{payment}/reverse', 'reverse')->name('reverse');
            });

        // P04.06 read-only history of one subscription.
        Route::get('/{clinic}/subscriptions/{term}/events', [SubscriptionEventController::class, 'index'])
            ->where(['clinic' => '[0-9]+', 'term' => '[0-9]+'])
            ->middleware(['can:'.Permission::VIEW_CLINIC_SUBSCRIPTIONS, 'can:'.Permission::VIEW_SUBSCRIPTION_EVENTS])
            ->name('subscriptions.events.index');
        Route::prefix('/{clinic}/subscriptions')->name('subscriptions.')
            ->where(['clinic' => '[0-9]+', 'term' => '[0-9]+'])
            ->middleware('can:'.Permission::VIEW_CLINIC_SUBSCRIPTIONS)
            ->group(function () {
                Route::get('/', [ClinicSubscriptionController::class, 'index'])->name('index');
                Route::middleware('can:'.Permission::MANAGE_CLINIC_SUBSCRIPTIONS)->group(function () {
                    Route::post('/', [ClinicSubscriptionController::class, 'store'])->name('store');
                    Route::patch('/{term}/cancel', [ClinicSubscriptionController::class, 'cancel'])->name('cancel');
                    Route::patch('/{term}/renewal', [ClinicSubscriptionController::class, 'renewal'])->name('renewal');
                });
            });
        Route::prefix('/{clinic}/ui-translations')
            ->name('ui-translations.')
            ->where(['clinic' => '[0-9]+'])
            ->middleware('clinic.permission:'.Permission::VIEW_CLINIC_UI_TRANSLATIONS_SCOPED)
            ->group(function (): void {
                Route::get('/', [ClinicUiTranslationController::class, 'index'])->name('index');
                Route::put('/', [ClinicUiTranslationController::class, 'save'])->name('update');
                Route::patch('/{override}/review', [ClinicUiTranslationController::class, 'review'])->whereNumber('override')->name('review');
            });
        // Cross-border access approvals: list, submit and decide. No edit and no delete route.
        Route::prefix('/{clinic}/cross-border-approvals')
            ->name('cross-border-approvals.')
            ->where(['clinic' => '[0-9]+', 'approval' => '[0-9]+'])
            ->middleware('can:'.Permission::VIEW_CROSS_BORDER_APPROVALS)
            ->group(function () {
                Route::get('/', [CrossBorderApprovalController::class, 'index'])->name('index');
                Route::post('/', [CrossBorderApprovalController::class, 'store'])
                    ->middleware('can:'.Permission::SUBMIT_CROSS_BORDER_APPROVALS)->name('store');
                Route::patch('/{approval}/decision', [CrossBorderApprovalController::class, 'decide'])
                    ->middleware('can:'.Permission::DECIDE_CROSS_BORDER_APPROVALS)->name('decide');
            });
        Route::prefix('/{clinic}/departments/{department}/positions')->name('departments.positions.')
            ->where(['clinic' => '[0-9]+', 'department' => '[0-9]+', 'position' => '[0-9]+'])
            ->middleware('can:'.Permission::VIEW_POSITIONS)
            ->group(function () {
                Route::get('/', [PositionController::class, 'index'])->name('index');
                Route::middleware('can:'.Permission::MANAGE_POSITIONS)->group(function () {
                    Route::post('/', [PositionController::class, 'store'])->name('store');
                    Route::put('/{position}', [PositionController::class, 'update'])->name('update');
                    Route::patch('/{position}/status', [PositionController::class, 'status'])->name('status');
                });
            });
        // Table 45 services of one clinic. Deactivated, never deleted.
        Route::prefix('/{clinic}/services')
            ->name('services.')
            ->where(['clinic' => '[0-9]+', 'clinicService' => '[0-9]+', 'price' => '[0-9]+'])
            ->middleware('can:'.Permission::VIEW_CLINIC_SERVICES)
            ->group(function () {
                Route::get('/', [ClinicServiceController::class, 'index'])->name('index');
                Route::middleware('can:'.Permission::MANAGE_CLINIC_SERVICES)->group(function () {
                    Route::post('/', [ClinicServiceController::class, 'store'])->name('store');
                    Route::put('/{clinicService}', [ClinicServiceController::class, 'update'])->name('update');
                    Route::patch('/{clinicService}/status', [ClinicServiceController::class, 'status'])->name('status');
                });
                Route::middleware('can:'.Permission::MANAGE_CLINIC_SERVICE_TRANSLATIONS)
                    ->prefix('/{clinicService}/translations/{locale}')->name('translations.')
                    ->where(['locale' => '[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*'])
                    ->group(function () {
                        Route::put('/', [ClinicServiceTranslationController::class, 'update'])->name('update');
                        Route::delete('/', [ClinicServiceTranslationController::class, 'destroy'])->name('destroy');
                    });
                // Table 47 prices of one clinic service.
                Route::prefix('/{clinicService}/prices')->name('prices.')
                    ->middleware('can:'.Permission::VIEW_CLINIC_SERVICE_PRICES)
                    ->group(function () {
                        Route::get('/', [ClinicServicePriceController::class, 'index'])->name('index');
                        Route::middleware('can:'.Permission::MANAGE_CLINIC_SERVICE_PRICES)->group(function () {
                            Route::post('/', [ClinicServicePriceController::class, 'store'])->name('store');
                            Route::put('/{price}', [ClinicServicePriceController::class, 'update'])->name('update');
                            Route::patch('/{price}/status', [ClinicServicePriceController::class, 'status'])->name('status');
                            Route::patch('/{price}/end', [ClinicServicePriceController::class, 'end'])->name('end');
                            Route::delete('/{price}', [ClinicServicePriceController::class, 'destroy'])->name('destroy');
                        });
                    });
            });
        // T05.01 departments of one clinic. Deactivated, never deleted.
        Route::prefix('/{clinic}/departments')
            ->name('departments.')
            ->where(['clinic' => '[0-9]+', 'department' => '[0-9]+'])
            ->middleware('can:'.Permission::VIEW_DEPARTMENTS)
            ->group(function () {
                Route::get('/', [DepartmentController::class, 'index'])->name('index');
                Route::middleware('can:'.Permission::MANAGE_DEPARTMENTS)->group(function () {
                    Route::post('/', [DepartmentController::class, 'store'])->name('store');
                    Route::put('/{department}', [DepartmentController::class, 'update'])->name('update');
                    Route::patch('/{department}/status', [DepartmentController::class, 'status'])->name('status');
                });
            });
        Route::prefix('/{clinic}/supported-locales')
            ->name('supported-locales.')
            ->where(['clinic' => '[0-9]+'])
            ->middleware('can:'.Permission::VIEW_CLINIC_SUPPORTED_LOCALES)
            ->group(function () {
                Route::get('/', [ClinicSupportedLocaleController::class, 'index'])->name('index');
                Route::put('/{locale}', [ClinicSupportedLocaleController::class, 'update'])
                    ->where('locale', '[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*')
                    ->middleware('can:'.Permission::MANAGE_CLINIC_SUPPORTED_LOCALES)->name('update');
            });
        // T02.05 Branch working hours: the week is replaced as a whole, so there is one PUT and no delete route.
        Route::prefix('/{clinic}/branches/{branch}/working-hours')
            ->name('branches.working-hours.')
            ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+'])
            ->scopeBindings()
            ->middleware('can:'.Permission::VIEW_BRANCH_WORKING_HOURS)
            ->group(function () {
                Route::get('/', [BranchWorkingHoursController::class, 'index'])->name('index');
                Route::put('/', [BranchWorkingHoursController::class, 'update'])
                    ->middleware('can:'.Permission::MANAGE_BRANCH_WORKING_HOURS)->name('update');
            });
        Route::prefix('/{clinic}/branches/{branch}/supported-locales')
            ->name('branches.supported-locales.')
            ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+'])
            ->scopeBindings()
            ->middleware('can:'.Permission::VIEW_BRANCH_SUPPORTED_LOCALES)
            ->group(function () {
                Route::get('/', [BranchSupportedLocaleController::class, 'index'])->name('index');
                Route::put('/{locale}', [BranchSupportedLocaleController::class, 'update'])
                    ->where('locale', '[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*')
                    ->middleware('can:'.Permission::MANAGE_BRANCH_SUPPORTED_LOCALES)->name('update');
            });
        Route::prefix('/{clinic}/branches/{branch}/settings')
            ->name('branches.settings.')
            ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+'])
            ->scopeBindings()
            ->middleware('can:'.Permission::VIEW_BRANCH_SETTINGS)
            ->group(function () {
                Route::get('/', [BranchSettingsController::class, 'show'])->name('show');
                Route::post('/templates', [BranchSettingsController::class, 'storeTemplate'])
                    ->middleware('can:'.Permission::MANAGE_BRANCH_SETTINGS)->name('templates.store');
                Route::put('/', [BranchSettingsController::class, 'update'])
                    ->middleware('can:'.Permission::MANAGE_BRANCH_SETTINGS)->name('update');
            });
        // T02.07 Branch translations: one row per branch and language, replaced by PUT and removed by DELETE.
        Route::prefix('/{clinic}/branches/{branch}/translations')
            ->name('branches.translations.')
            ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'locale' => '[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*'])
            ->scopeBindings()
            ->middleware('can:'.Permission::VIEW_BRANCH_TRANSLATIONS)
            ->group(function () {
                Route::get('/', [BranchTranslationController::class, 'index'])->name('index');
                Route::middleware('can:'.Permission::MANAGE_BRANCH_TRANSLATIONS)->group(function () {
                    Route::put('/{locale}', [BranchTranslationController::class, 'update'])->name('update');
                    Route::delete('/{locale}', [BranchTranslationController::class, 'destroy'])->name('destroy');
                });
            });
        // T02.06 Branch closures: list, details, create and change future closures. No delete route.
        Route::prefix('/{clinic}/branches/{branch}/closures')
            ->name('branches.closures.')
            ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'closure' => '[0-9]+'])
            ->scopeBindings()
            ->middleware('can:'.Permission::VIEW_BRANCH_CLOSURES)
            ->group(function () {
                Route::get('/', [BranchClosureController::class, 'index'])->name('index');
                Route::get('/{closure}', [BranchClosureController::class, 'show'])->name('show');
                Route::post('/', [BranchClosureController::class, 'store'])
                    ->middleware('can:'.Permission::MANAGE_BRANCH_CLOSURES)->name('store');
                Route::put('/{closure}', [BranchClosureController::class, 'update'])
                    ->middleware('can:'.Permission::MANAGE_BRANCH_CLOSURES)->name('update');
            });
        // T04.01 Branch memberships: grant, change and move between statuses. No delete route.
        Route::prefix('/{clinic}/branches/{branch}/memberships')
            ->name('branches.memberships.')
            ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'membership' => '[0-9]+'])
            ->scopeBindings()
            ->middleware('can:'.Permission::VIEW_BRANCH_MEMBERSHIPS)
            ->group(function () {
                Route::get('/', [BranchMembershipController::class, 'index'])->name('index');
                Route::middleware('can:'.Permission::MANAGE_BRANCH_MEMBERSHIPS)->group(function () {
                    Route::post('/', [BranchMembershipController::class, 'store'])->name('store');
                    Route::put('/{membership}', [BranchMembershipController::class, 'update'])->name('update');
                    Route::patch('/{membership}/status', [BranchMembershipController::class, 'status'])->name('status');
                });
            });
        // T04.02 Clinic roles of one membership. Viewing needs the membership list permission too.
        Route::prefix('/{clinic}/branches/{branch}/memberships/{membership}/roles')
            ->name('branches.memberships.roles.')
            ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'membership' => '[0-9]+', 'role' => '[0-9]+'])
            ->scopeBindings()
            ->middleware(['can:'.Permission::VIEW_BRANCH_MEMBERSHIPS, 'can:'.Permission::VIEW_BRANCH_ROLES])
            ->group(function () {
                Route::get('/', [BranchRoleController::class, 'index'])->name('index');
                Route::middleware('can:'.Permission::MANAGE_BRANCH_ROLES)->group(function () {
                    Route::post('/', [BranchRoleController::class, 'store'])->name('store');
                    Route::delete('/{role}', [BranchRoleController::class, 'destroy'])->name('destroy');
                });
            });
        Route::prefix('/{clinic}/branches/{branch}/licenses')
            ->name('branches.licenses.')
            ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+'])
            ->scopeBindings()
            ->middleware('can:'.Permission::VIEW_BRANCH_LICENSES)
            ->group(function () {
                Route::get('/', [BranchLicenseController::class, 'index'])->name('index');
                Route::post('/', [BranchLicenseController::class, 'store'])->middleware('can:'.Permission::MANAGE_BRANCH_LICENSES)->name('store');
                Route::put('/{license}', [BranchLicenseController::class, 'update'])->whereNumber('license')
                    ->middleware('can:'.Permission::MANAGE_BRANCH_LICENSES)->name('update');
                Route::delete('/{license}', [BranchLicenseController::class, 'destroy'])->whereNumber('license')
                    ->middleware('can:'.Permission::MANAGE_BRANCH_LICENSES)->name('destroy');
                Route::post('/{license}/restore', [BranchLicenseController::class, 'restore'])->whereNumber('license')
                    ->middleware('can:'.Permission::MANAGE_BRANCH_LICENSES)->name('restore');
                Route::patch('/{license}/decision', [BranchLicenseController::class, 'decide'])->whereNumber('license')
                    ->middleware('can:'.Permission::VERIFY_BRANCH_LICENSES)->name('decide');
            });
        Route::prefix('/{clinic}/branches/{branch}/contacts')
            ->name('branches.contacts.')
            ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+'])
            ->scopeBindings()
            ->middleware('can:'.Permission::VIEW_BRANCH_CONTACTS)
            ->group(function () {
                Route::get('/', [BranchContactController::class, 'index'])->name('index');
                Route::middleware('can:'.Permission::MANAGE_BRANCH_CONTACTS)->group(function () {
                    Route::post('/', [BranchContactController::class, 'store'])->name('store');
                    Route::put('/{contact}', [BranchContactController::class, 'update'])->whereNumber('contact')->name('update');
                    Route::delete('/{contact}', [BranchContactController::class, 'destroy'])->whereNumber('contact')->name('destroy');
                });
            });
        Route::prefix('/{clinic}/branches/{branch}/addresses')
            ->name('branches.addresses.')
            ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+'])
            ->scopeBindings()
            ->middleware('can:'.Permission::VIEW_BRANCH_ADDRESSES)
            ->group(function () {
                Route::get('/', [BranchAddressController::class, 'index'])->name('index');
                Route::middleware('can:'.Permission::MANAGE_BRANCH_ADDRESSES)->group(function () {
                    Route::post('/', [BranchAddressController::class, 'store'])->name('store');
                    Route::put('/{address}', [BranchAddressController::class, 'update'])->whereNumber('address')->name('update');
                    Route::delete('/{address}', [BranchAddressController::class, 'destroy'])->whereNumber('address')->name('destroy');
                    Route::post('/{address}/restore', [BranchAddressController::class, 'restore'])->whereNumber('address')->name('restore');
                });
            });
        Route::middleware('can:'.Permission::VIEW_CLINICS)->group(function () {
            Route::get('/', [ClinicController::class, 'index'])->name('index');
            Route::get('/export/xlsx', [ClinicController::class, 'exportXlsx'])->name('export.xlsx');
            Route::get('/export/pdf', [ClinicController::class, 'exportPdf'])->name('export.pdf');
            Route::get('/{clinic}/branches', [BranchController::class, 'index'])->whereNumber('clinic')->name('branches.index');
            Route::prefix('/{clinic}/translations/{locale}')
                ->name('translations.')
                ->where(['clinic' => '[0-9]+', 'locale' => '[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*'])
                ->middleware('can:'.Permission::MANAGE_CLINIC_TRANSLATIONS)
                ->group(function () {
                    Route::put('/', [ClinicTranslationController::class, 'update'])->name('update');
                    Route::delete('/', [ClinicTranslationController::class, 'destroy'])->name('destroy');
                });
        });

        Route::post('/', [ClinicController::class, 'store'])->middleware('can:'.Permission::CREATE_CLINICS)->name('store');
        Route::middleware('can:'.Permission::UPDATE_CLINICS)->group(function () {
            Route::put('/{clinic}', [ClinicController::class, 'update'])->whereNumber('clinic')->name('update');
            // One named route per status change.
            foreach (['activate', 'suspend', 'reactivate', 'close'] as $action) {
                Route::patch("/{clinic}/{$action}", [ClinicController::class, $action])->whereNumber('clinic')->name($action);
            }
        });

        Route::middleware('can:'.Permission::MANAGE_CLINICS)->group(function () {

            // Branches. No delete route: branches are closed instead.
            Route::post('/{clinic}/branches', [BranchController::class, 'store'])->whereNumber('clinic')->name('branches.store');
            Route::put('/{clinic}/branches/{branch}', [BranchController::class, 'update'])
                ->whereNumber(['clinic', 'branch'])->name('branches.update');
            Route::patch('/{clinic}/branches/{branch}/status', [BranchController::class, 'updateStatus'])
                ->whereNumber(['clinic', 'branch'])->name('branches.status.update');
            Route::patch('/{clinic}/branches/{branch}/main', [BranchController::class, 'makeMain'])
                ->whereNumber(['clinic', 'branch'])->name('branches.main.update');
        });
    });
