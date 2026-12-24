<?php

use App\Http\Controllers\Clinic\Management\StockLocationController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinics/{clinic}/branches/{branch}/stock-locations')->name('clinic.stock-locations.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'location' => '[0-9]+'])
    ->middleware(['auth', 'branch.permission:'.Permission::VIEW_STOCK_LOCATIONS])
    ->controller(StockLocationController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_STOCK_LOCATIONS)->name('store');
        Route::put('/{location}', 'update')->middleware('branch.permission:'.Permission::UPDATE_STOCK_LOCATIONS)->name('update');
        Route::patch('/{location}/activate', 'activate')->middleware('branch.permission:'.Permission::UPDATE_STOCK_LOCATIONS)->name('activate');
        Route::patch('/{location}/deactivate', 'deactivate')->middleware('branch.permission:'.Permission::UPDATE_STOCK_LOCATIONS)->name('deactivate');
        Route::delete('/{location}', 'destroy')->middleware('branch.permission:'.Permission::UPDATE_STOCK_LOCATIONS)->name('destroy');
        Route::post('/{location}/restore', 'restore')->middleware('branch.permission:'.Permission::UPDATE_STOCK_LOCATIONS)->name('restore');
    });
