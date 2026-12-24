<?php

use App\Http\Controllers\Platform\SpecialtyController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Table 109. Every route needs the view permission; writes need create or update. No delete route. The platform
// owner or a role grant only: the open-access switch never applies.
Route::prefix('platform/master-data/specialties')
    ->name('platform.master-data.specialties.')
    ->middleware(['auth', 'can:'.Permission::VIEW_SPECIALTIES])
    ->group(function () {
        Route::get('/', [SpecialtyController::class, 'index'])->name('index');
        Route::post('/', [SpecialtyController::class, 'store'])->middleware('can:'.Permission::CREATE_SPECIALTIES)->name('store');
        Route::put('/{specialty}', [SpecialtyController::class, 'update'])->whereNumber('specialty')->middleware('can:'.Permission::UPDATE_SPECIALTIES)->name('update');
        Route::patch('/{specialty}/status', [SpecialtyController::class, 'status'])->whereNumber('specialty')->middleware('can:'.Permission::UPDATE_SPECIALTIES)->name('status');
        Route::put('/{specialty}/translations', [SpecialtyController::class, 'translations'])->whereNumber('specialty')->middleware('can:'.Permission::UPDATE_SPECIALTIES)->name('translations');
    });
