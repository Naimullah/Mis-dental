<?php

use App\Http\Controllers\Clinic\TreatmentPlans\TreatmentMaterialUsageController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinics/{clinic}/branches/{branch}/treatment-sessions/{session}/materials')
    ->name('clinic.treatment_material_usages.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'session' => '[0-9]+', 'usage' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_PATIENTS,
        'branch.permission:'.Permission::VIEW_TREATMENT_SESSIONS, 'branch.permission:'.Permission::VIEW_TREATMENT_MATERIAL_USAGES])
    ->controller(TreatmentMaterialUsageController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_TREATMENT_MATERIAL_USAGES)->name('store');
        Route::put('/{usage}', 'update')->middleware('branch.permission:'.Permission::UPDATE_TREATMENT_MATERIAL_USAGES)->name('update');
        Route::patch('/{usage}/post', 'post')->middleware('branch.permission:'.Permission::POST_TREATMENT_MATERIAL_USAGES)->name('post');
        Route::patch('/{usage}/reverse', 'reverse')->middleware('branch.permission:'.Permission::REVERSE_TREATMENT_MATERIAL_USAGES)->name('reverse');
    });
