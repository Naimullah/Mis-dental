<?php

use App\Http\Controllers\Platform\DiagnosisCodes\DiagnosisCodeController;
use App\Models\DiagnosisCodes\DiagnosisCode;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Platform catalog: managed by platform users (Gate policy). No delete of data: a code is archived and restored.
Route::prefix('platform/master-data/diagnosis-codes')->name('platform.master-data.diagnosis-codes.')
    ->middleware(['auth', 'can:viewAny,'.DiagnosisCode::class])
    ->controller(DiagnosisCodeController::class)->where(['diagnosis' => '[0-9]+'])
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('/{diagnosis}', 'update')->name('update');
        Route::delete('/{diagnosis}', 'destroy')->name('destroy');
        Route::patch('/{diagnosis}/restore', 'restore')->name('restore');
    });

// Read-only list of reviewed, active codes for clinical use at one branch (JSON for the later dental chart).
Route::get('clinics/{clinic}/branches/{branch}/diagnosis-codes', [DiagnosisCodeController::class, 'branchIndex'])
    ->whereNumber(['clinic', 'branch'])
    ->middleware(['auth', 'branch.permission:'.Permission::VIEW_BRANCH_DIAGNOSIS_CODES])
    ->name('clinic.diagnosis-codes.index');
