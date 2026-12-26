<?php

use App\Http\Controllers\Clinic\Finance\PayrollPeriodController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinic/{clinic}/payroll-periods')->name('clinic.payroll-periods.')
    ->where(['clinic' => '[0-9]+', 'period' => '[0-9]+'])
    ->middleware(['auth', 'clinic.permission:'.Permission::VIEW_PAYROLL_PERIODS])
    ->controller(PayrollPeriodController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('clinic.permission:'.Permission::CREATE_PAYROLL_PERIODS)->name('store');
        Route::put('/{period}', 'update')->middleware('clinic.permission:'.Permission::UPDATE_PAYROLL_PERIODS)->name('update');
        Route::post('/{period}/start-processing', 'startProcessing')->middleware('clinic.permission:'.Permission::UPDATE_PAYROLL_PERIODS)->name('start-processing');
        Route::post('/{period}/close', 'close')->middleware('clinic.permission:'.Permission::UPDATE_PAYROLL_PERIODS)->name('close');
        Route::post('/{period}/return-to-open', 'returnToOpen')->middleware('clinic.permission:'.Permission::UPDATE_PAYROLL_PERIODS)->name('return-to-open');
        Route::delete('/{period}', 'destroy')->middleware('clinic.permission:'.Permission::UPDATE_PAYROLL_PERIODS)->name('destroy');
        Route::post('/{period}/restore', 'restore')->middleware('clinic.permission:'.Permission::UPDATE_PAYROLL_PERIODS)->name('restore');
    });
