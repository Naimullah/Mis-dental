<?php

use App\Http\Controllers\Platform\MedicalConditions\MedicalConditionController;
use App\Http\Controllers\Platform\MedicalConditions\MedicalConditionTranslationController;
use App\Models\MedicalConditions\MedicalCondition;
use App\Models\MedicalConditions\MedicalConditionTranslation;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('platform/master-data/medical-conditions')->name('platform.master-data.medical-conditions.')
    ->middleware(['auth', 'can:viewAny,'.MedicalCondition::class])
    ->controller(MedicalConditionController::class)->where(['condition' => '[0-9]+'])
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('/{condition}', 'update')->name('update');
        Route::delete('/{condition}', 'destroy')->name('destroy');
        Route::patch('/{condition}/restore', 'restore')->name('restore');
    });

Route::prefix('platform/master-data/medical-conditions/{condition}/translations')
    ->name('platform.master-data.medical-condition-translations.')
    ->middleware(['auth', 'can:viewAny,'.MedicalConditionTranslation::class])
    ->controller(MedicalConditionTranslationController::class)->where(['condition' => '[0-9]+', 'locale' => '[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*'])
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::put('/{locale}', 'upsert')->name('upsert');
    });

Route::get('clinics/{clinic}/branches/{branch}/medical-conditions', [MedicalConditionController::class, 'index'])
    ->whereNumber(['clinic', 'branch'])
    ->middleware(['auth', 'branch.permission:'.Permission::VIEW_BRANCH_MEDICAL_CONDITIONS])
    ->name('clinic.medical-conditions.index');
