<?php

use App\Http\Controllers\Clinic\Management\GoodsReceiptItemController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinics/{clinic}/branches/{branch}/goods-receipts/{receipt}/items')->name('clinic.goods-receipt-items.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'receipt' => '[0-9]+', 'line' => '[0-9]+'])
    ->middleware(['auth', 'branch.permission:'.Permission::VIEW_GOODS_RECEIPTS, 'branch.permission:'.Permission::VIEW_GOODS_RECEIPT_ITEMS])
    ->controller(GoodsReceiptItemController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_GOODS_RECEIPT_ITEMS)->name('store');
        Route::put('/{line}', 'update')->middleware('branch.permission:'.Permission::UPDATE_GOODS_RECEIPT_ITEMS)->name('update');
        Route::delete('/{line}', 'destroy')->middleware('branch.permission:'.Permission::UPDATE_GOODS_RECEIPT_ITEMS)->name('destroy');
    });
