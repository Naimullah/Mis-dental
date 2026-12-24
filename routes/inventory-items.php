<?php

use App\Http\Controllers\Clinic\Management\InventoryItemController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Table 123, clinic portal. Every query is limited to the clinic in the URL. DELETE archives.
Route::prefix('clinic/{clinic}/inventory-items')->name('clinic.inventory-items.')
    ->where(['clinic' => '[0-9]+', 'item' => '[0-9]+'])
    ->middleware(['auth', 'clinic.permission:'.Permission::VIEW_INVENTORY_ITEMS])
    ->controller(InventoryItemController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('clinic.permission:'.Permission::CREATE_INVENTORY_ITEMS)->name('store');
        Route::put('/{item}', 'update')->middleware('clinic.permission:'.Permission::UPDATE_INVENTORY_ITEMS)->name('update');
        Route::patch('/{item}/status', 'status')->middleware('clinic.permission:'.Permission::UPDATE_INVENTORY_ITEMS)->name('status');
        Route::delete('/{item}', 'destroy')->middleware('clinic.permission:'.Permission::UPDATE_INVENTORY_ITEMS)->name('destroy');
        Route::post('/{item}/restore', 'restore')->middleware('clinic.permission:'.Permission::UPDATE_INVENTORY_ITEMS)->name('restore');
    });
