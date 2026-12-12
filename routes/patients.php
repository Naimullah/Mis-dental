<?php

use App\Http\Controllers\Clinic\PatientController;
use App\Models\Permission;
use Illuminate\Support\Facades\Route;

Route::get('patient-registry', [PatientController::class, 'branches'])
    ->middleware(['auth', 'cache.headers:private;no_store'])
    ->name('clinic.patients.branches');

Route::prefix('clinics/{clinic}/branches/{branch}/patients')
    ->name('clinic.patients.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'patient' => '[0-9]+'])
    ->middleware(['auth', 'branch.permission:'.Permission::VIEW_PATIENTS, 'cache.headers:private;no_store'])
    ->group(function (): void {
        Route::get('/', [PatientController::class, 'index'])->name('index');
        Route::get('/{patient}', [PatientController::class, 'show'])->name('show');
        Route::middleware('branch.permission:'.Permission::CREATE_PATIENTS)->group(function (): void {
            Route::get('/register', [PatientController::class, 'create'])->name('create');
            Route::post('/', [PatientController::class, 'store'])->name('store');
        });
        Route::middleware('branch.permission:'.Permission::UPDATE_PATIENTS)->group(function (): void {
            Route::middleware('branch.permission:'.Permission::VIEW_SENSITIVE_PATIENT_DATA)->group(function (): void {
                Route::get('/{patient}/edit', [PatientController::class, 'edit'])->name('edit');
                Route::put('/{patient}', [PatientController::class, 'update'])->name('update');
            });
            Route::patch('/{patient}/deactivate', [PatientController::class, 'deactivate'])->name('deactivate');
            Route::patch('/{patient}/reactivate', [PatientController::class, 'reactivate'])->name('reactivate');
            Route::patch('/{patient}/mark-deceased', [PatientController::class, 'markDeceased'])->name('mark-deceased');
        });
    });
