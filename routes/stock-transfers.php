<?php

use App\Http\Controllers\Clinic\Management\StockTransferController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinics/{clinic}/branches/{branch}/stock-transfers')->name('clinic.stock-transfers.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'transfer' => '[0-9]+'])
    ->middleware(['auth', 'branch.permission:'.Permission::VIEW_STOCK_TRANSFERS])
    ->controller(StockTransferController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_STOCK_TRANSFERS)->name('store');
        Route::put('/{transfer}', 'update')->middleware('branch.permission:'.Permission::UPDATE_STOCK_TRANSFERS)->name('update');
        Route::post('/{transfer}/items', 'addItem')->middleware('branch.permission:'.Permission::UPDATE_STOCK_TRANSFERS)->name('items');
        Route::patch('/{transfer}/{movement}', 'move')->whereIn('movement', ['ship', 'receive'])
            ->middleware('branch.permission:'.Permission::UPDATE_STOCK_TRANSFERS)->name('move');
        Route::patch('/{transfer}/approve', 'approve')->middleware('branch.permission:'.Permission::APPROVE_STOCK_TRANSFERS)->name('approve');
        Route::patch('/{transfer}/cancel', 'cancel')->middleware('branch.permission:'.Permission::CANCEL_STOCK_TRANSFERS)->name('cancel');
        Route::delete('/{transfer}', 'archive')->middleware('branch.permission:'.Permission::UPDATE_STOCK_TRANSFERS)->name('archive');
        Route::post('/{transfer}/restore', 'restore')->middleware('branch.permission:'.Permission::UPDATE_STOCK_TRANSFERS)->name('restore');
    });
