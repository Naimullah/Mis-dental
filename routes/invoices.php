<?php

use App\Http\Controllers\Clinic\Finance\InvoiceController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Branch-scoped: every route needs an active membership of {branch} that grants the view permission and the action's own.
// One route per state change and no delete route: invoices are voided, never removed.
Route::prefix('clinics/{clinic}/branches/{branch}/invoices')->name('clinic.invoices.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'invoice' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_INVOICES])
    ->controller(InvoiceController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/{invoice}', 'show')->name('show');
        Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_INVOICES)->name('store');
        Route::put('/{invoice}', 'update')->middleware('branch.permission:'.Permission::UPDATE_INVOICES)->name('update');
        Route::post('/{invoice}/issue', 'issue')->middleware('branch.permission:'.Permission::ISSUE_INVOICES)->name('issue');
        Route::patch('/{invoice}/void', 'void')->middleware('branch.permission:'.Permission::VOID_INVOICES)->name('void');
    });
