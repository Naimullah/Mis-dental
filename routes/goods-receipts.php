<?php

use App\Http\Controllers\Clinic\Management\GoodsReceiptController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinics/{clinic}/branches/{branch}/goods-receipts')->name('clinic.goods-receipts.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'receipt' => '[0-9]+'])
    ->middleware(['auth', 'branch.permission:'.Permission::VIEW_GOODS_RECEIPTS])
    ->controller(GoodsReceiptController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_GOODS_RECEIPTS)->name('store');
        Route::put('/{receipt}', 'update')->middleware('branch.permission:'.Permission::UPDATE_GOODS_RECEIPTS)->name('update');
        Route::patch('/{receipt}/post', 'post')->middleware('branch.permission:'.Permission::POST_GOODS_RECEIPTS)->name('post');
        Route::patch('/{receipt}/reverse', 'reverse')->middleware('branch.permission:'.Permission::REVERSE_GOODS_RECEIPTS)->name('reverse');
    });
