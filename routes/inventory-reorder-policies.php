<?php

use App\Http\Controllers\Clinic\Management\InventoryReorderPolicyController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinics/{clinic}/branches/{branch}/inventory-reorder-policies')->name('clinic.inventory-reorder-policies.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'policy' => '[0-9]+'])
    ->middleware(['auth', 'branch.permission:'.Permission::VIEW_INVENTORY_REORDER_POLICIES])
    ->controller(InventoryReorderPolicyController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_INVENTORY_REORDER_POLICIES)->name('store');
        Route::middleware('branch.permission:'.Permission::UPDATE_INVENTORY_REORDER_POLICIES)->group(function (): void {
            Route::put('/{policy}', 'update')->name('update');
            Route::patch('/{policy}/activate', 'activate')->name('activate');
            Route::patch('/{policy}/deactivate', 'deactivate')->name('deactivate');
            Route::delete('/{policy}', 'archive')->name('archive');
            Route::post('/{policy}/restore', 'restore')->name('restore');
        });
    });
