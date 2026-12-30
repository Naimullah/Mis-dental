<?php

use App\Http\Controllers\Clinic\Management\SupplierInvoiceController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Table 165. A bill is voided, never deleted: there is no DELETE route.
Route::prefix('clinic/{clinic}/supplier-invoices')->name('clinic.supplier-invoices.')
    ->where(['clinic' => '[0-9]+', 'invoice' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'clinic.permission:'.Permission::VIEW_SUPPLIER_INVOICES])
    ->controller(SupplierInvoiceController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('clinic.permission:'.Permission::CREATE_SUPPLIER_INVOICES)->name('store');
        Route::put('/{invoice}', 'update')->middleware('clinic.permission:'.Permission::UPDATE_SUPPLIER_INVOICES)->name('update');
        Route::patch('/{invoice}/approve', 'approve')->middleware('clinic.permission:'.Permission::APPROVE_SUPPLIER_INVOICES)->name('approve');
        Route::patch('/{invoice}/void', 'void')->middleware('clinic.permission:'.Permission::VOID_SUPPLIER_INVOICES)->name('void');
    });
