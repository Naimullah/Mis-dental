<?php

use App\Http\Controllers\Clinic\Finance\PaymentAllocationController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinics/{clinic}/branches/{branch}/payment-allocations')->name('clinic.payment_allocations.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'allocation' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_PAYMENT_ALLOCATIONS])
    ->controller(PaymentAllocationController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_PAYMENT_ALLOCATIONS)->name('store');
        Route::put('/{allocation}', 'update')->middleware('branch.permission:'.Permission::UPDATE_PAYMENT_ALLOCATIONS)->name('update');
    });
