<?php

use App\Http\Controllers\Clinic\Finance\PayrollItemController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinic/{clinic}/payrolls/{payroll}/items')->name('clinic.payroll-items.')
    ->where(['clinic' => '[0-9]+', 'payroll' => '[0-9]+', 'item' => '[0-9]+'])
    ->middleware(['auth', 'clinic.permission:'.Permission::VIEW_PAYROLL_ITEMS])
    ->controller(PayrollItemController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('clinic.permission:'.Permission::CREATE_PAYROLL_ITEMS)->name('store');
        Route::put('/{item}', 'update')->middleware('clinic.permission:'.Permission::UPDATE_PAYROLL_ITEMS)->name('update');
        Route::delete('/{item}', 'destroy')->middleware('clinic.permission:'.Permission::UPDATE_PAYROLL_ITEMS)->name('destroy');
    });
