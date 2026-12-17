<?php

use App\Http\Controllers\Platform\Services\ServiceController;
use App\Http\Controllers\Platform\Services\ServiceTranslationController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Table 43 services. No delete route.
Route::prefix('platform/master-data/services')
    ->name('platform.master-data.services.')
    ->where(['service' => '[0-9]+'])
    ->middleware(['auth', 'can:'.Permission::VIEW_SERVICES])
    ->group(function () {
        Route::get('/', [ServiceController::class, 'index'])->name('index');
        Route::middleware('can:'.Permission::MANAGE_SERVICES)->group(function () {
            Route::post('/', [ServiceController::class, 'store'])->name('store');
            Route::put('/{service}', [ServiceController::class, 'update'])->name('update');
            Route::patch('/{service}/status', [ServiceController::class, 'status'])->name('status');
        });
        Route::middleware('can:'.Permission::MANAGE_SERVICE_TRANSLATIONS)
            ->prefix('/{service}/translations/{locale}')->name('translations.')
            ->where(['locale' => '[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*'])
            ->group(function () {
                Route::put('/', [ServiceTranslationController::class, 'update'])->name('update');
                Route::delete('/', [ServiceTranslationController::class, 'destroy'])->name('destroy');
            });
    });
