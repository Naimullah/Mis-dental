<?php

use App\Http\Controllers\Clinic\Finance\ExpenseController;
use Illuminate\Support\Facades\Route;

// ExpensePolicy enforces the active membership and permissions at each branch.
Route::prefix('clinic/{clinic}/expenses')->name('clinic.expenses.')
    ->where(['clinic' => '[0-9]+', 'expense' => '[0-9]+'])
    ->middleware('auth')->controller(ExpenseController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('/{expense}', 'update')->name('update');
        Route::delete('/{expense}', 'archive')->name('archive');
        foreach (['approve', 'reject', 'void', 'restore'] as $action) {
            Route::post('/{expense}/'.$action, $action)->name($action);
        }
    });
