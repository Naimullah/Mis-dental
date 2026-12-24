<?php

use App\Http\Controllers\Clinic\Management\SupplierController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinic/{clinic}/suppliers')->name('clinic.suppliers.')
    ->where(['clinic' => '[0-9]+', 'supplier' => '[0-9]+'])
    ->middleware(['auth', 'clinic.permission:'.Permission::VIEW_SUPPLIERS])
    ->controller(SupplierController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('clinic.permission:'.Permission::CREATE_SUPPLIERS)->name('store');
        Route::middleware('clinic.permission:'.Permission::UPDATE_SUPPLIERS)->group(function (): void {
            Route::put('/{supplier}', 'update')->name('update');
            foreach (['block', 'unblock', 'activate', 'deactivate'] as $action) {
                Route::patch('/{supplier}/'.$action, 'transition')->defaults('action', $action)->name($action);
            }
            Route::delete('/{supplier}', 'archive')->name('archive');
            Route::post('/{supplier}/restore', 'restore')->name('restore');
        });
    });
