<?php

use App\Http\Controllers\Clinic\Finance\FinancialTransferController;
use Illuminate\Support\Facades\Route;

// There is no delete route. The controller and service check access to both accounts.
Route::prefix('clinic/{clinic}/financial-transfers')->name('clinic.financial-transfers.')
    ->where(['clinic' => '[0-9]+', 'transfer' => '[0-9]+'])
    ->middleware('auth')->controller(FinancialTransferController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('/{transfer}', 'update')->name('update');
        Route::post('/{transfer}/cancel', 'cancel')->name('cancel');
        Route::post('/{transfer}/post', 'post')->name('post');
        Route::post('/{transfer}/reverse', 'reverse')->name('reverse');
    });
