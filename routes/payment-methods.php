<?php

use App\Http\Controllers\PaymentMethodController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'cache.headers:private;no_store'])->controller(PaymentMethodController::class)->group(function (): void {
    Route::prefix('platform/payment-methods')->name('platform.payment_methods.')
        ->where(['code' => '[A-Z][A-Z0-9_]{0,39}'])->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::put('/{code}', 'update')->name('update');
            Route::patch('/{code}/archive', 'archive')->name('archive');
            Route::patch('/{code}/restore', 'restore')->name('restore');
        });

    Route::get('clinics/{clinic}/branches/{branch}/payment-methods', 'catalog')
        ->whereNumber(['clinic', 'branch'])
        ->middleware('branch.permission:'.Permission::BRANCH_VIEW_PAYMENT_METHODS)
        ->name('clinic.payment_methods.catalog');
});
