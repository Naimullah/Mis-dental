<?php

use App\Http\Controllers\Clinic\Patients\PatientAddressController;
use App\Http\Controllers\Clinic\Patients\PatientAllergyController;
use App\Http\Controllers\Clinic\Patients\PatientBranchAccessController;
use App\Http\Controllers\Clinic\Patients\PatientBranchRequestController;
use App\Http\Controllers\Clinic\Patients\PatientBranchRequestEventController;
use App\Http\Controllers\Clinic\Patients\PatientCommunicationMethodController;
use App\Http\Controllers\Clinic\Patients\PatientContactController;
use App\Http\Controllers\Clinic\Patients\PatientMedicalConditionController;
use App\Http\Controllers\Clinic\Patients\PatientMedicationController;
use App\Http\Controllers\Clinic\Patients\PatientRegistryController;
use App\Http\Controllers\Clinic\Patients\PatientController;
use App\Http\Controllers\Clinic\Patients\PatientDocumentController;
use App\Http\Controllers\Clinic\Patients\PatientToothEventController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::get('patient-registry', [PatientController::class, 'branches'])
    ->middleware(['auth', 'cache.headers:private;no_store'])
    ->name('clinic.patients.branches');

Route::get('clinics/{clinic}/branches/{branch}/patient-addresses', [PatientAddressController::class, 'index'])
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+'])
    ->middleware(['auth', 'branch.permission:'.Permission::VIEW_PATIENTS, 'branch.permission:'.Permission::VIEW_SENSITIVE_PATIENT_DATA,
        'branch.permission:'.Permission::VIEW_PATIENT_ADDRESSES, 'cache.headers:private;no_store'])
    ->name('clinic.patients.addresses.index');

Route::prefix('clinics/{clinic}/branches/{branch}/patients')
    ->name('clinic.patients.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'patient' => '[0-9]+', 'method' => '[0-9]+', 'contact' => '[0-9]+', 'allergy' => '[0-9]+', 'medication' => '[0-9]+'])
    ->middleware(['auth', 'branch.permission:'.Permission::VIEW_PATIENTS, 'cache.headers:private;no_store'])
    ->group(function (): void {
        Route::get('/', [PatientController::class, 'index'])->name('index');
        Route::middleware(['branch.permission:'.Permission::VIEW_SENSITIVE_PATIENT_DATA, 'branch.permission:'.Permission::VIEW_PATIENT_MEDICAL_CONDITIONS])
            ->prefix('/{patient}/medical-conditions')->group(function (): void {
                Route::post('/', PatientMedicalConditionController::class)->middleware('branch.permission:'.Permission::CREATE_PATIENT_MEDICAL_CONDITIONS)->name('conditions.store');
                Route::put('/{entry}', PatientMedicalConditionController::class)->whereNumber('entry')->middleware('branch.permission:'.Permission::UPDATE_PATIENT_MEDICAL_CONDITIONS)->name('conditions.update');
            });
        Route::get('/{patient}', [PatientController::class, 'show'])->name('show');
        Route::middleware(['branch.permission:'.Permission::VIEW_SENSITIVE_PATIENT_DATA, 'branch.permission:'.Permission::VIEW_CLINICAL_PATIENT_DOCUMENTS])
            ->prefix('/{patient}/clinical-documents')->name('clinical-documents.')->controller(PatientDocumentController::class)->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'write')->name('upload');
                Route::post('/{document}/supersede', 'write')->whereNumber('document')->name('supersede');
                Route::patch('/{document}/mark-error', 'write')->whereNumber('document')->name('mark-error');
                Route::post('/{document}/download', 'download')->whereNumber('document')->name('download');
                Route::patch('/{document}/teeth', 'write')->whereNumber('document')->name('teeth');
            });
        Route::middleware(['branch.permission:'.Permission::VIEW_SENSITIVE_PATIENT_DATA, 'branch.permission:'.Permission::VIEW_PATIENT_TOOTH_EVENTS])
            ->prefix('/{patient}/tooth-events')->name('tooth-events.')->controller(PatientToothEventController::class)->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_PATIENT_TOOTH_EVENTS)->name('store');
            });
        Route::middleware('branch.permission:'.Permission::VIEW_SENSITIVE_PATIENT_DATA)
            ->prefix('/{patient}')->controller(PatientRegistryController::class)->group(function (): void {
                Route::post('/addresses', [PatientAddressController::class, 'store'])->name('addresses.store');
                Route::patch('/addresses/{record}/end', [PatientAddressController::class, 'end'])->whereNumber('record')->name('addresses.end');
                Route::post('/identity-documents', 'document')->name('documents.store');
                Route::patch('/identity-documents/{record}/verify', 'verifyDocument')->whereNumber('record')->name('documents.verify');
                Route::patch('/identity-documents/{record}/primary', 'primary')->whereNumber('record')->name('documents.primary');
                Route::get('/duplicate-reviews/{record}/notes', [PatientController::class, 'reviewNotes'])->whereNumber('record')->name('duplicates.notes');
                Route::post('/duplicate-reviews', 'open')->name('duplicates.open');
                Route::patch('/duplicate-reviews/{record}', 'decide')->whereNumber('record')->name('duplicates.decide');
                Route::post('/contact-methods/{method}/send-code', 'send')->name('contacts.send');
                Route::post('/contact-methods/{method}/verify', 'confirm')->name('contacts.confirm');
            });
        Route::middleware('branch.permission:'.Permission::CREATE_PATIENTS)->group(function (): void {
            Route::get('/register', [PatientController::class, 'create'])->name('create');
            Route::post('/', [PatientController::class, 'store'])->name('store');
        });
        Route::middleware('branch.permission:'.Permission::VIEW_PATIENT_ALLERGIES)->controller(PatientAllergyController::class)
            ->prefix('/{patient}/allergies')->name('patient-allergies.')->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_PATIENT_ALLERGIES)->name('store');
                Route::middleware('branch.permission:'.Permission::UPDATE_PATIENT_ALLERGIES)->group(function (): void {
                    Route::put('/{allergy}', 'update')->name('update');
                    Route::patch('/{allergy}/activate', 'activate')->name('activate');
                    Route::patch('/{allergy}/deactivate', 'deactivate')->name('deactivate');
                    Route::patch('/{allergy}/mark-entered-in-error', 'markEnteredInError')->name('mark-entered-in-error');
                    Route::patch('/{allergy}/review', 'review')->name('review');
                });
            });
        Route::middleware(['branch.permission:'.Permission::VIEW_SENSITIVE_PATIENT_DATA, 'branch.permission:'.Permission::VIEW_PATIENT_MEDICATIONS])
            ->controller(PatientMedicationController::class)->prefix('/{patient}/medications')->name('patient-medications.')->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_PATIENT_MEDICATIONS)->name('store');
                Route::middleware('branch.permission:'.Permission::UPDATE_PATIENT_MEDICATIONS)->group(function (): void {
                    Route::put('/{medication}', 'update')->name('update');
                    Route::patch('/{medication}/stop', 'stop')->name('stop');
                    Route::patch('/{medication}/resume', 'resume')->name('resume');
                    Route::patch('/{medication}/mark-entered-in-error', 'markEnteredInError')->name('mark-entered-in-error');
                });
            });
        Route::middleware('branch.permission:'.Permission::UPDATE_PATIENTS)->group(function (): void {
            Route::middleware('branch.permission:'.Permission::VIEW_SENSITIVE_PATIENT_DATA)->group(function (): void {
                Route::get('/{patient}/edit', [PatientController::class, 'edit'])->name('edit');
                Route::put('/{patient}', [PatientController::class, 'update'])->name('update');
                Route::controller(PatientCommunicationMethodController::class)->prefix('/{patient}/contact-methods')->name('contacts.')->group(function (): void {
                    Route::post('/', 'store')->name('store');
                    Route::put('/{method}', 'update')->name('update');
                    Route::delete('/{method}', 'destroy')->name('destroy');
                    Route::patch('/{method}/restore', 'restore')->name('restore');
                });
                Route::controller(PatientContactController::class)->prefix('/{patient}/contacts')->name('patient-contacts.')->group(function (): void {
                    Route::post('/', 'store')->name('store');
                    Route::put('/{contact}', 'update')->name('update');
                    Route::delete('/{contact}', 'destroy')->name('destroy');
                    Route::patch('/{contact}/restore', 'restore')->name('restore');
                });
            });
            Route::patch('/{patient}/deactivate', [PatientController::class, 'deactivate'])->name('deactivate');
            Route::patch('/{patient}/reactivate', [PatientController::class, 'reactivate'])->name('reactivate');
            Route::patch('/{patient}/mark-deceased', [PatientController::class, 'markDeceased'])->name('mark-deceased');
        });
    });

Route::prefix('clinics/{clinic}/branches/{branch}/patients/{patient}/branch-access')
    ->name('clinic.patient-branch-access.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'patient' => '[0-9]+', 'grant' => '[0-9]+'])
    ->middleware(['auth', 'branch.permission:'.Permission::VIEW_PATIENTS, 'cache.headers:private;no_store'])
    ->group(function (): void {
        Route::get('/', [PatientBranchAccessController::class, 'index'])->name('index')
            ->middleware('branch.permission:'.Permission::VIEW_PATIENT_BRANCH_ACCESS);
        Route::post('/', [PatientBranchAccessController::class, 'store'])->name('store')
            ->middleware('branch.permission:'.Permission::GRANT_PATIENT_BRANCH_ACCESS);
        Route::patch('/{grant}', [PatientBranchAccessController::class, 'revoke'])->name('revoke')
            ->middleware('branch.permission:'.Permission::REVOKE_PATIENT_BRANCH_ACCESS);
    });

Route::prefix('clinics/{clinic}/branches/{branch}/branch-requests')
    ->name('clinic.patient-branch-requests.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'branchRequest' => '[0-9]+', 'action' => 'submit|accept|reject|start|complete|cancel'])
    ->middleware(['auth', 'branch.permission:'.Permission::VIEW_PATIENTS, 'branch.permission:'.Permission::VIEW_PATIENT_BRANCH_REQUESTS, 'cache.headers:private;no_store'])
    ->group(function (): void {
        Route::get('/', [PatientBranchRequestController::class, 'index'])->name('index');
        Route::get('/{branchRequest}/events', PatientBranchRequestEventController::class)->name('events.index')
            ->middleware('branch.permission:'.Permission::VIEW_PATIENT_BRANCH_REQUEST_EVENTS);
        Route::post('/', [PatientBranchRequestController::class, 'store'])->name('store')
            ->middleware('branch.permission:'.Permission::CREATE_PATIENT_BRANCH_REQUESTS);
        Route::put('/{branchRequest}', [PatientBranchRequestController::class, 'update'])->name('update')
            ->middleware('branch.permission:'.Permission::UPDATE_PATIENT_BRANCH_REQUESTS);
        // The service checks the permission and side that each named action needs.
        Route::patch('/{branchRequest}/{action}', [PatientBranchRequestController::class, 'act'])->name('act');
    });
