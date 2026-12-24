<?php

use App\Http\Controllers\Clinic\TreatmentPlans\SessionProcedureController;
use App\Http\Controllers\Clinic\TreatmentPlans\TreatmentSessionController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinics/{clinic}/branches/{branch}/treatment-sessions')->name('clinic.treatment_sessions.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'session' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_PATIENTS,
        'branch.permission:'.Permission::VIEW_TREATMENT_SESSIONS])
    ->controller(TreatmentSessionController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/options', 'options')->name('options');
        Route::get('/{session}', 'show')->name('show');
        Route::post('/', 'write')->name('create');
        Route::put('/{session}', 'write')->name('update');
        Route::patch('/{session}/start', 'write')->name('start');
        Route::patch('/{session}/complete', 'write')->name('complete');
        Route::patch('/{session}/sign', 'write')->name('sign');
        Route::patch('/{session}/cancel', 'write')->name('cancel');
    });

Route::prefix('clinics/{clinic}/branches/{branch}/treatment-sessions/{session}/procedures')->name('clinic.session_procedures.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'session' => '[0-9]+', 'procedure' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_PATIENTS,
        'branch.permission:'.Permission::VIEW_TREATMENT_SESSIONS, 'branch.permission:'.Permission::VIEW_SESSION_PROCEDURES])
    ->controller(SessionProcedureController::class)->group(function (): void {
        // No delete route: a procedure entered in error is voided and kept.
        Route::get('/', 'index')->name('index');
        Route::get('/options', 'options')->name('options');
        Route::get('/{procedure}', 'show')->name('show');
        Route::post('/', 'write')->name('create');
        Route::put('/{procedure}', 'write')->name('update');
        Route::patch('/{procedure}/perform', 'write')->name('perform');
        Route::patch('/{procedure}/sign', 'write')->name('sign');
        Route::patch('/{procedure}/void', 'write')->name('void');
    });

Route::prefix('clinics/{clinic}/branches/{branch}/treatment-sessions/{session}/procedures/{procedure}/teeth')->name('clinic.procedure_teeth.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'session' => '[0-9]+', 'procedure' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_PATIENTS, 'branch.permission:'.Permission::VIEW_TREATMENT_SESSIONS,
        'branch.permission:'.Permission::VIEW_SESSION_PROCEDURES, 'branch.permission:'.Permission::VIEW_PROCEDURE_TEETH])
    ->controller(SessionProcedureController::class)->group(function (): void {
        // The teeth of a planned procedure are replaced as a whole set; there is no delete route.
        Route::get('/', 'teeth')->name('show');
        Route::put('/', 'write')->name('update');
    });
