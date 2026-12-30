<?php

use App\Http\Controllers\Clinic\Management\StockTransactionController;
use App\Http\Controllers\Clinic\Management\StockTransactionLineController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinics/{clinic}/branches/{branch}/stock-transactions')->name('clinic.stock-transactions.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'transaction' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_STOCK_TRANSACTIONS])
    ->controller(StockTransactionController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_STOCK_TRANSACTIONS)->name('store');
        Route::put('/{transaction}', 'update')->middleware('branch.permission:'.Permission::UPDATE_STOCK_TRANSACTIONS)->name('update');
        Route::patch('/{transaction}/post', 'post')->middleware('branch.permission:'.Permission::POST_STOCK_TRANSACTIONS)->name('post');
        Route::patch('/{transaction}/reverse', 'reverse')->middleware('branch.permission:'.Permission::REVERSE_STOCK_TRANSACTIONS)->name('reverse');
    });

Route::prefix('clinics/{clinic}/branches/{branch}/stock-transactions/{transaction}/lines')
    ->name('clinic.stock-transactions.lines.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'transaction' => '[0-9]+', 'line' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_STOCK_TRANSACTIONS,
        'branch.permission:'.Permission::VIEW_STOCK_TRANSACTION_LINES])
    ->controller(StockTransactionLineController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_STOCK_TRANSACTION_LINES)->name('store');
        Route::put('/{line}', 'update')->middleware('branch.permission:'.Permission::UPDATE_STOCK_TRANSACTION_LINES)->name('update');
    });
