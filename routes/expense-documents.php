<?php

use App\Http\Controllers\Clinic\Finance\ExpenseDocumentController;
use Illuminate\Support\Facades\Route;

Route::prefix('clinic/{clinic}/expenses/{expense}/documents')->name('clinic.expenses.documents.')
    ->where(['clinic' => '[0-9]+', 'expense' => '[0-9]+', 'document' => '[0-9]+'])
    ->middleware('auth')->controller(ExpenseDocumentController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('/{document}/download', 'download')->name('download');
        Route::put('/{document}', 'update')->name('update');
        Route::delete('/{document}', 'archive')->name('archive');
        Route::post('/{document}/restore', 'restore')->name('restore');
    });
