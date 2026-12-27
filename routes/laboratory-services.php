<?php

use App\Http\Controllers\Clinic\Management\LaboratoryServiceController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Table 147. There is no permanent delete; the DELETE route archives.
Route::prefix('clinic/{clinic}/laboratory-services')->name('clinic.laboratory-services.')
    ->where(['clinic' => '[0-9]+', 'service' => '[0-9]+'])
    ->middleware(['auth', 'clinic.permission:'.Permission::VIEW_LABORATORY_SERVICES])
    ->controller(LaboratoryServiceController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('clinic.permission:'.Permission::CREATE_LABORATORY_SERVICES)->name('store');
        Route::middleware('clinic.permission:'.Permission::UPDATE_LABORATORY_SERVICES)->group(function (): void {
            Route::put('/{service}', 'update')->name('update');
            foreach (['activate', 'deactivate'] as $action) {
                Route::patch('/{service}/'.$action, 'transition')->defaults('action', $action)->name($action);
            }
            Route::delete('/{service}', 'archive')->name('archive');
            Route::post('/{service}/restore', 'restore')->name('restore');
        });
    });
