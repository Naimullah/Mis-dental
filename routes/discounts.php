<?php

use App\Http\Controllers\Clinic\Finance\DiscountController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Branch-scoped, under one invoice. One route per state change; archive is a mark, never a removal.
Route::prefix('clinics/{clinic}/branches/{branch}/invoices/{invoice}/discounts')->name('clinic.discounts.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'invoice' => '[0-9]+', 'discount' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_INVOICES, 'branch.permission:'.Permission::VIEW_DISCOUNTS])
    ->controller(DiscountController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_DISCOUNTS)->name('store');
        Route::put('/{discount}', 'update')->middleware('branch.permission:'.Permission::UPDATE_DISCOUNTS)->name('update');
        Route::patch('/{discount}/approve', 'approve')->middleware('branch.permission:'.Permission::APPROVE_DISCOUNTS)->name('approve');
        Route::patch('/{discount}/reject', 'reject')->middleware('branch.permission:'.Permission::APPROVE_DISCOUNTS)->name('reject');
        Route::patch('/{discount}/revoke', 'revoke')->middleware('branch.permission:'.Permission::APPROVE_DISCOUNTS)->name('revoke');
        Route::patch('/{discount}/archive', 'archive')->middleware('branch.permission:'.Permission::UPDATE_DISCOUNTS)->name('archive');
        Route::patch('/{discount}/restore', 'restore')->middleware('branch.permission:'.Permission::UPDATE_DISCOUNTS)->name('restore');
    });
