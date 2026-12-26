<?php

use App\Http\Controllers\Clinic\Finance\PayrollBranchAllocationController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// {payroll} is the payroll whose split is saved or cleared. Create or update is decided per branch in the service.
Route::prefix('clinic/{clinic}/payroll-allocations')->name('clinic.payroll-allocations.')
    ->where(['clinic' => '[0-9]+', 'payroll' => '[0-9]+'])
    ->middleware(['auth', 'clinic.permission:'.Permission::VIEW_PAYROLL_BRANCH_ALLOCATIONS])
    ->controller(PayrollBranchAllocationController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::put('/{payroll}', 'update')->name('update');
        Route::delete('/{payroll}', 'destroy')->name('destroy');
    });
