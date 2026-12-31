<?php

use App\Http\Controllers\Clinic\TreatmentPlans\TreatmentPlanController;
use App\Http\Controllers\Clinic\TreatmentPlans\TreatmentPlanItemController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinics/{clinic}/branches/{branch}/treatment-plans')->name('clinic.treatment_plans.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'plan' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_PATIENTS,
        'branch.permission:'.Permission::VIEW_TREATMENT_PLANS])
    ->controller(TreatmentPlanController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/options', 'options')->name('options');
        Route::get('/{plan}', 'show')->name('show');
        Route::post('/', 'write')->name('create');
        Route::put('/{plan}', 'write')->name('update');
        Route::patch('/{plan}/propose', 'write')->name('propose');
        Route::patch('/{plan}/accept', 'write')->name('accept');
        Route::patch('/{plan}/reject', 'write')->name('reject');
        Route::patch('/{plan}/start', 'write')->name('start');
        Route::patch('/{plan}/complete', 'write')->name('complete');
        Route::patch('/{plan}/cancel', 'write')->name('cancel');
        Route::post('/{plan}/revise', 'write')->name('revise');
    });

Route::prefix('clinics/{clinic}/branches/{branch}/treatment-plans/{plan}/items')->name('clinic.treatment_plan_items.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'plan' => '[0-9]+', 'item' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_PATIENTS,
        'branch.permission:'.Permission::VIEW_TREATMENT_PLANS, 'branch.permission:'.Permission::VIEW_TREATMENT_PLAN_ITEMS])
    ->controller(TreatmentPlanItemController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/options', 'options')->name('options');
        Route::get('/{item}', 'show')->name('show');
        Route::post('/', 'write')->name('create');
        Route::put('/{item}', 'write')->name('update');
        Route::get('/{item}/teeth', 'teeth')->name('teeth.show');
        Route::put('/{item}/teeth', 'write')->name('teeth.update');
        Route::patch('/{item}/complete', 'write')->name('complete');
        Route::patch('/{item}/cancel', 'write')->name('cancel');
    });
