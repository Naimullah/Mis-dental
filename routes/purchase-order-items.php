<?php

use App\Http\Controllers\Clinic\Management\PurchaseOrderItemController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinics/{clinic}/branches/{branch}/purchase-orders/{order}/items')->name('clinic.purchase-order-items.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'order' => '[0-9]+', 'line' => '[0-9]+'])
    ->middleware(['auth', 'branch.permission:'.Permission::VIEW_PURCHASE_ORDERS, 'branch.permission:'.Permission::VIEW_PURCHASE_ORDER_ITEMS])
    ->controller(PurchaseOrderItemController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_PURCHASE_ORDER_ITEMS)->name('store');
        Route::put('/{line}', 'update')->middleware('branch.permission:'.Permission::UPDATE_PURCHASE_ORDER_ITEMS)->name('update');
        Route::delete('/{line}', 'archive')->middleware('branch.permission:'.Permission::ARCHIVE_PURCHASE_ORDER_ITEMS)->name('archive');
        Route::post('/{line}/restore', 'restore')->middleware('branch.permission:'.Permission::RESTORE_PURCHASE_ORDER_ITEMS)->name('restore');
    });
