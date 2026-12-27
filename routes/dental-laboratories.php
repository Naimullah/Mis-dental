<?php

use App\Http\Controllers\Clinic\Management\DentalLaboratoryController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Table 146. There is no permanent delete; the DELETE route archives.
Route::prefix('clinic/{clinic}/dental-laboratories')->name('clinic.dental-laboratories.')
    ->where(['clinic' => '[0-9]+', 'laboratory' => '[0-9]+'])
    ->middleware(['auth', 'clinic.permission:'.Permission::VIEW_DENTAL_LABORATORIES])
    ->controller(DentalLaboratoryController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('clinic.permission:'.Permission::CREATE_DENTAL_LABORATORIES)->name('store');
        Route::middleware('clinic.permission:'.Permission::UPDATE_DENTAL_LABORATORIES)->group(function (): void {
            Route::put('/{laboratory}', 'update')->name('update');
            foreach (['activate', 'deactivate'] as $action) {
                Route::patch('/{laboratory}/'.$action, 'transition')->defaults('action', $action)->name($action);
            }
            Route::delete('/{laboratory}', 'archive')->name('archive');
            Route::post('/{laboratory}/restore', 'restore')->name('restore');
        });
    });
