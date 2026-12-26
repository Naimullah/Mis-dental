<?php

use App\Http\Controllers\Clinic\Finance\RecurringExpenseController;
use Illuminate\Support\Facades\Route;

// No clinic.permission middleware: it admits administrators only, and branch users may use this page.
// RecurringExpensePolicy decides per branch in the controller and service.
Route::prefix('clinic/{clinic}/recurring-expenses')->name('clinic.recurring-expenses.')
    ->where(['clinic' => '[0-9]+', 'expense' => '[0-9]+'])
    ->middleware('auth')
    ->controller(RecurringExpenseController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('/{expense}', 'update')->name('update');
        Route::delete('/{expense}', 'destroy')->name('destroy');
        Route::post('/{expense}/restore', 'restore')->name('restore');
    });
