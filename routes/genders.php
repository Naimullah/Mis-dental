<?php

use App\Http\Controllers\Platform\Genders\GenderController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('platform/master-data/genders')->name('platform.master-data.genders.')
    ->middleware(['auth', 'can:'.Permission::VIEW_GENDERS])->group(function (): void {
        Route::get('/', [GenderController::class, 'index'])->name('index');
        Route::get('/{gender}', [GenderController::class, 'show'])->name('show');
        Route::middleware('can:'.Permission::MANAGE_GENDERS)->group(function (): void {
            Route::post('/', [GenderController::class, 'store'])->name('store');
            Route::put('/{gender}', [GenderController::class, 'update'])->name('update');
            Route::patch('/{gender}/status', [GenderController::class, 'status'])->name('status');
        });
    });

Route::prefix('clinics/{clinic}/branches/{branch}/genders')->name('clinic.genders.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+'])
    ->middleware(['auth', 'branch.permission:'.Permission::VIEW_BRANCH_GENDERS])->group(function (): void {
        Route::get('/', [GenderController::class, 'index'])->name('index');
        Route::get('/{gender}', [GenderController::class, 'show'])->name('show');
    });
