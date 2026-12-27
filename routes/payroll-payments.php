<?php

use App\Http\Controllers\Clinic\Finance\PayrollPaymentController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// There is no delete route.
Route::prefix('clinic/{clinic}/payroll-payments')->name('clinic.payroll-payments.')
    ->where(['clinic' => '[0-9]+', 'payment' => '[0-9]+'])
    ->middleware(['auth', 'clinic.permission:'.Permission::VIEW_PAYROLL_PAYMENTS])
    ->controller(PayrollPaymentController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('clinic.permission:'.Permission::CREATE_PAYROLL_PAYMENTS)->name('store');
        Route::put('/{payment}', 'update')->middleware('clinic.permission:'.Permission::UPDATE_PAYROLL_PAYMENTS)->name('update');
        Route::post('/{payment}/cancel', 'cancel')->middleware('clinic.permission:'.Permission::REVERSE_PAYROLL_PAYMENTS)->name('cancel');
        Route::post('/{payment}/post', 'post')->middleware('clinic.permission:'.Permission::POST_PAYROLL_PAYMENTS)->name('post');
        Route::post('/{payment}/reverse', 'reverse')->middleware('clinic.permission:'.Permission::REVERSE_PAYROLL_PAYMENTS)->name('reverse');
    });
