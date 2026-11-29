<?php

use App\Http\Controllers\Platform\BranchController;
use App\Http\Controllers\Platform\BranchAddressController;
use App\Http\Controllers\Platform\BranchContactController;
use App\Http\Controllers\Platform\BranchLicenseController;
use App\Http\Controllers\Platform\BranchClosureController;
use App\Http\Controllers\Platform\BranchWorkingHoursController;
use App\Http\Controllers\Platform\ClinicAddressController;
use App\Http\Controllers\Platform\ClinicContactController;
use App\Http\Controllers\Platform\ClinicController;
use App\Http\Controllers\Platform\ClinicLicenseController;
use App\Http\Controllers\Platform\ClinicLegalEntityController;
use App\Http\Controllers\Platform\ClinicSettingsController;
use App\Http\Controllers\Platform\ClinicTranslationController;
use App\Http\Controllers\Platform\LegalEntityTaxRegistrationController;
use App\Models\Permission;
use Illuminate\Support\Facades\Route;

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

Route::prefix('platform/tenants/legal-entity-tax-registrations')
    ->name('platform.tenants.legal-entity-tax-registrations.')
    ->middleware(['auth', 'can:'.Permission::VIEW_LEGAL_ENTITY_TAX_REGISTRATIONS])
    ->scopeBindings()
    ->group(function () {
        Route::get('/', [LegalEntityTaxRegistrationController::class, 'index'])->name('index');
        Route::middleware('can:'.Permission::MANAGE_LEGAL_ENTITY_TAX_REGISTRATIONS)->group(function () {
            Route::post('/{clinic}/{legalEntity}', [LegalEntityTaxRegistrationController::class, 'store'])
                ->whereNumber(['clinic', 'legalEntity'])->name('store');
            Route::patch('/{clinic}/{legalEntity}/{taxRegistration}/close', [LegalEntityTaxRegistrationController::class, 'close'])
                ->whereNumber(['clinic', 'legalEntity', 'taxRegistration'])->name('close');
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

        Route::middleware('can:'.Permission::MANAGE_CLINICS)->group(function () {
            Route::post('/', [ClinicController::class, 'store'])->name('store');
            Route::put('/{clinic}', [ClinicController::class, 'update'])->whereNumber('clinic')->name('update');
            Route::patch('/{clinic}/status', [ClinicController::class, 'updateStatus'])->whereNumber('clinic')->name('status.update');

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
