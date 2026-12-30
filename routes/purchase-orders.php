<?php

use App\Http\Controllers\Clinic\Management\PurchaseOrderController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinics/{clinic}/branches/{branch}/purchase-orders')->name('clinic.purchase-orders.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'order' => '[0-9]+'])
    ->middleware(['auth', 'branch.permission:'.Permission::VIEW_PURCHASE_ORDERS])
    ->controller(PurchaseOrderController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_PURCHASE_ORDERS)->name('store');
        Route::put('/{order}', 'update')->middleware('branch.permission:'.Permission::UPDATE_PURCHASE_ORDERS)->name('update');
        Route::patch('/{order}/approve', 'approve')->middleware('branch.permission:'.Permission::APPROVE_PURCHASE_ORDERS)->name('approve');
        Route::patch('/{order}/cancel', 'cancel')->middleware('branch.permission:'.Permission::CANCEL_PURCHASE_ORDERS)->name('cancel');
        Route::delete('/{order}', 'archive')->middleware('branch.permission:'.Permission::ARCHIVE_PURCHASE_ORDERS)->name('archive');
        Route::post('/{order}/restore', 'restore')->middleware('branch.permission:'.Permission::RESTORE_PURCHASE_ORDERS)->name('restore');
    });
