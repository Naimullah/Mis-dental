<?php

use App\Http\Controllers\Clinic\Finance\ExpenseBranchAllocationController;
use Illuminate\Support\Facades\Route;

// {expense} is the expense whose split is saved or cleared. Branch access is decided in the controller and service.
Route::prefix('clinic/{clinic}/expense-allocations')->name('clinic.expense-allocations.')
    ->where(['clinic' => '[0-9]+', 'expense' => '[0-9]+'])
    ->middleware('auth')->controller(ExpenseBranchAllocationController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::put('/{expense}', 'update')->name('update');
        Route::delete('/{expense}', 'destroy')->name('destroy');
    });
