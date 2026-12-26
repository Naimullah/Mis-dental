<?php

use App\Http\Controllers\Clinic\Finance\PayrollController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinic/{clinic}/payrolls')->name('clinic.payrolls.')
    ->where(['clinic' => '[0-9]+', 'payroll' => '[0-9]+'])
    ->middleware(['auth', 'clinic.permission:'.Permission::VIEW_PAYROLLS])
    ->controller(PayrollController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('clinic.permission:'.Permission::CREATE_PAYROLLS)->name('store');
        Route::put('/{payroll}', 'update')->middleware('clinic.permission:'.Permission::UPDATE_PAYROLLS)->name('update');
        Route::post('/{payroll}/approve', 'approve')->middleware('clinic.permission:'.Permission::APPROVE_PAYROLLS)->name('approve');
        Route::post('/{payroll}/pay', 'pay')->middleware('clinic.permission:'.Permission::PAY_PAYROLLS)->name('pay');
        Route::post('/{payroll}/void', 'voidDraft')->middleware('clinic.permission:'.Permission::REVERSE_PAYROLLS)->name('void');
        Route::post('/{payroll}/reverse', 'reverse')->middleware('clinic.permission:'.Permission::REVERSE_PAYROLLS)->name('reverse');
    });
