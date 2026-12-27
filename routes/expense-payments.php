<?php

use App\Http\Controllers\Clinic\Finance\ExpensePaymentController;
use Illuminate\Support\Facades\Route;

// There is no delete route. The controller and service check branch access.
Route::prefix('clinic/{clinic}/expenses/{expense}/payments')->name('clinic.expenses.payments.')
    ->where(['clinic' => '[0-9]+', 'expense' => '[0-9]+', 'payment' => '[0-9]+'])
    ->middleware('auth')->controller(ExpensePaymentController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('/{payment}', 'update')->name('update');
        Route::post('/{payment}/cancel', 'cancel')->name('cancel');
        Route::post('/{payment}/post', 'post')->name('post');
        Route::post('/{payment}/reverse', 'reverse')->name('reverse');
    });
