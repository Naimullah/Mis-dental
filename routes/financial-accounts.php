<?php

use App\Http\Controllers\Clinic\Finance\FinancialAccountController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Branch-scoped: every route needs an active membership of {branch} that grants the view permission and the action's own.
// No delete route: accounts are archived and restored. Reveal is a POST because it is audited.
Route::prefix('clinics/{clinic}/branches/{branch}/financial-accounts')->name('clinic.financial_accounts.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'account' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_FINANCIAL_ACCOUNTS])
    ->controller(FinancialAccountController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_FINANCIAL_ACCOUNTS)->name('store');
        Route::put('/{account}', 'update')->middleware('branch.permission:'.Permission::UPDATE_FINANCIAL_ACCOUNTS)->name('update');
        Route::patch('/{account}/archive', 'archive')->middleware('branch.permission:'.Permission::ARCHIVE_FINANCIAL_ACCOUNTS)->name('archive');
        Route::patch('/{account}/restore', 'restore')->middleware('branch.permission:'.Permission::RESTORE_FINANCIAL_ACCOUNTS)->name('restore');
        Route::post('/{account}/reveal', 'reveal')->middleware('branch.permission:'.Permission::REVEAL_FINANCIAL_ACCOUNTS)->name('reveal');
    });
