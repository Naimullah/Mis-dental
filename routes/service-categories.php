<?php

use App\Http\Controllers\Platform\Services\ServiceCategoryController;
use App\Http\Controllers\Platform\Services\ServiceCategoryTranslationController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Table 41 service categories. No delete route.
Route::prefix('platform/master-data/service-categories')
    ->name('platform.master-data.service-categories.')
    ->where(['category' => '[0-9]+'])
    ->middleware(['auth', 'can:'.Permission::VIEW_SERVICE_CATEGORIES])
    ->group(function () {
        Route::get('/', [ServiceCategoryController::class, 'index'])->name('index');
        Route::middleware('can:'.Permission::MANAGE_SERVICE_CATEGORIES)->group(function () {
            Route::post('/', [ServiceCategoryController::class, 'store'])->name('store');
            Route::put('/{category}', [ServiceCategoryController::class, 'update'])->name('update');
            Route::patch('/{category}/status', [ServiceCategoryController::class, 'status'])->name('status');
        });
        Route::middleware('can:'.Permission::MANAGE_SERVICE_CATEGORY_TRANSLATIONS)
            ->prefix('/{category}/translations/{locale}')->name('translations.')
            ->where(['locale' => '[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*'])
            ->group(function () {
                Route::put('/', [ServiceCategoryTranslationController::class, 'update'])->name('update');
                Route::delete('/', [ServiceCategoryTranslationController::class, 'destroy'])->name('destroy');
            });
    });
