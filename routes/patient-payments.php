<?php

use App\Http\Controllers\Clinic\Finance\PatientPaymentController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Branch-scoped: every route needs an active membership of {branch} that grants the view permission and the action's own.
Route::prefix('clinics/{clinic}/branches/{branch}/patient-payments')->name('clinic.patient_payments.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'payment' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_PATIENT_PAYMENTS])
    ->controller(PatientPaymentController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_PATIENT_PAYMENTS)->name('store');
        Route::put('/{payment}', 'update')->middleware('branch.permission:'.Permission::UPDATE_PATIENT_PAYMENTS)->name('update');
        Route::post('/{payment}/post', 'post')->middleware('branch.permission:'.Permission::POST_PATIENT_PAYMENTS)->name('post');
        Route::patch('/{payment}/reverse', 'reverse')->middleware('branch.permission:'.Permission::REVERSE_PATIENT_PAYMENTS)->name('reverse');
    });
