<?php

use App\Http\Controllers\Platform\MeasurementUnitController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Table 122. Every route needs the view permission; writes need create or update. No delete route. The platform
// owner or a role grant only: the open-access switch never applies.
Route::prefix('platform/master-data/measurement-units')
    ->name('platform.master-data.measurement-units.')
    ->where(['unit' => '[a-z][a-z0-9_]{0,39}'])
    ->middleware(['auth', 'can:'.Permission::VIEW_MEASUREMENT_UNITS])
    ->controller(MeasurementUnitController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('can:'.Permission::CREATE_MEASUREMENT_UNITS)->name('store');
        Route::put('/{unit}', 'update')->middleware('can:'.Permission::UPDATE_MEASUREMENT_UNITS)->name('update');
        Route::patch('/{unit}/status', 'status')->middleware('can:'.Permission::UPDATE_MEASUREMENT_UNITS)->name('status');
    });
