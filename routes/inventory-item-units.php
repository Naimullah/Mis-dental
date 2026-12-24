<?php

use App\Http\Controllers\Clinic\Management\InventoryItemUnitController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Table 124, clinic portal. Every query is limited to the clinic in the URL. DELETE archives.
Route::prefix('clinic/{clinic}/inventory-item-units')->name('clinic.inventory-item-units.')
    ->where(['clinic' => '[0-9]+', 'itemUnit' => '[0-9]+'])
    ->middleware(['auth', 'clinic.permission:'.Permission::VIEW_INVENTORY_ITEM_UNITS])
    ->controller(InventoryItemUnitController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('clinic.permission:'.Permission::CREATE_INVENTORY_ITEM_UNITS)->name('store');
        Route::put('/{itemUnit}', 'update')->middleware('clinic.permission:'.Permission::UPDATE_INVENTORY_ITEM_UNITS)->name('update');
        Route::delete('/{itemUnit}', 'destroy')->middleware('clinic.permission:'.Permission::UPDATE_INVENTORY_ITEM_UNITS)->name('destroy');
        Route::post('/{itemUnit}/restore', 'restore')->middleware('clinic.permission:'.Permission::UPDATE_INVENTORY_ITEM_UNITS)->name('restore');
    });
