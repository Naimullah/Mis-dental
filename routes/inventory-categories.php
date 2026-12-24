<?php

use App\Http\Controllers\Clinic\Management\InventoryCategoryController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinic/{clinic}/inventory-categories')->name('clinic.inventory-categories.')
    ->where(['clinic' => '[0-9]+', 'category' => '[0-9]+'])
    ->middleware(['auth', 'clinic.permission:'.Permission::VIEW_INVENTORY_CATEGORIES])
    ->controller(InventoryCategoryController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('clinic.permission:'.Permission::CREATE_INVENTORY_CATEGORIES)->name('store');
        Route::put('/{category}', 'update')->middleware('clinic.permission:'.Permission::UPDATE_INVENTORY_CATEGORIES)->name('update');
        Route::patch('/{category}/status', 'status')->middleware('clinic.permission:'.Permission::UPDATE_INVENTORY_CATEGORIES)->name('status');
        Route::delete('/{category}', 'destroy')->middleware('clinic.permission:'.Permission::UPDATE_INVENTORY_CATEGORIES)->name('destroy');
        Route::post('/{category}/restore', 'restore')->middleware('clinic.permission:'.Permission::UPDATE_INVENTORY_CATEGORIES)->name('restore');
    });
