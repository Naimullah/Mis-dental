<?php

use App\Http\Controllers\Platform\FindingCodes\FindingCodeController;
use App\Models\FindingCodes\FindingCode;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Platform catalog: managed by platform users (Gate policy). No delete of data: a code is archived and restored.
Route::prefix('platform/master-data/finding-codes')->name('platform.master-data.finding-codes.')
    ->middleware(['auth', 'can:viewAny,'.FindingCode::class])
    ->controller(FindingCodeController::class)->where(['finding' => '[0-9]+'])
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('/{finding}', 'update')->name('update');
        Route::delete('/{finding}', 'destroy')->name('destroy');
        Route::patch('/{finding}/restore', 'restore')->name('restore');
    });

// Read-only list of reviewed, active codes for clinical use at one branch (JSON for the later dental chart).
Route::get('clinics/{clinic}/branches/{branch}/finding-codes', [FindingCodeController::class, 'branchIndex'])
    ->whereNumber(['clinic', 'branch'])
    ->middleware(['auth', 'branch.permission:'.Permission::VIEW_BRANCH_FINDING_CODES])
    ->name('clinic.finding-codes.index');
