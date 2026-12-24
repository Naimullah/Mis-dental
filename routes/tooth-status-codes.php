<?php

use App\Http\Controllers\Platform\ToothStatusCodes\ToothStatusCodeController;
use App\Models\Permissions\Permission;
use App\Models\ToothStatusCodes\ToothStatusCode;
use Illuminate\Support\Facades\Route;

// Platform catalog: managed by platform users (Gate policy). No delete of data: a code is archived and restored.
Route::prefix('platform/master-data/tooth-status-codes')->name('platform.master-data.tooth-status-codes.')
    ->middleware(['auth', 'can:viewAny,'.ToothStatusCode::class])
    ->controller(ToothStatusCodeController::class)->where(['tooth_status' => '[0-9]+'])
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('/{tooth_status}', 'update')->name('update');
        Route::delete('/{tooth_status}', 'destroy')->name('destroy');
        Route::patch('/{tooth_status}/restore', 'restore')->name('restore');
    });

// Read-only list of reviewed, active codes for clinical use at one branch (JSON for the later dental chart).
Route::get('clinics/{clinic}/branches/{branch}/tooth-status-codes', [ToothStatusCodeController::class, 'branchIndex'])
    ->whereNumber(['clinic', 'branch'])
    ->middleware(['auth', 'branch.permission:'.Permission::VIEW_BRANCH_TOOTH_STATUS_CODES])
    ->name('clinic.tooth-status-codes.index');
