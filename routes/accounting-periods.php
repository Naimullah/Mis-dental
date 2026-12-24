<?php

use App\Http\Controllers\Clinic\Finance\AccountingPeriodController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinic/{clinic}/accounting-periods')->name('clinic.accounting-periods.')
    ->where(['clinic' => '[0-9]+', 'period' => '[0-9]+'])
    ->middleware(['auth', 'clinic.permission:'.Permission::VIEW_ACCOUNTING_PERIODS])
    ->controller(AccountingPeriodController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('clinic.permission:'.Permission::CREATE_ACCOUNTING_PERIODS)->name('store');
        Route::put('/{period}', 'update')->middleware('clinic.permission:'.Permission::UPDATE_ACCOUNTING_PERIODS)->name('update');
        Route::post('/{period}/start-closing', 'startClosing')->middleware('clinic.permission:'.Permission::UPDATE_ACCOUNTING_PERIODS)->name('start-closing');
        Route::post('/{period}/close', 'close')->middleware('clinic.permission:'.Permission::UPDATE_ACCOUNTING_PERIODS)->name('close');
        Route::post('/{period}/reopen', 'reopen')->middleware('clinic.permission:'.Permission::UPDATE_ACCOUNTING_PERIODS)->name('reopen');
        Route::delete('/{period}', 'destroy')->middleware('clinic.permission:'.Permission::UPDATE_ACCOUNTING_PERIODS)->name('destroy');
        Route::post('/{period}/restore', 'restore')->middleware('clinic.permission:'.Permission::UPDATE_ACCOUNTING_PERIODS)->name('restore');
    });
