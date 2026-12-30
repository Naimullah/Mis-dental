<?php

use App\Http\Controllers\Clinic\Management\SupplierInvoiceController;
use App\Http\Controllers\Clinic\Management\SupplierInvoiceItemController;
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

// Table 166. Lines of one bill; only a draft bill's lines can be changed or removed.
Route::prefix('clinic/{clinic}/supplier-invoices/{invoice}/items')->name('clinic.supplier-invoices.items.')
    ->where(['clinic' => '[0-9]+', 'invoice' => '[0-9]+', 'item' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'clinic.permission:'.Permission::VIEW_SUPPLIER_INVOICES,
        'clinic.permission:'.Permission::VIEW_SUPPLIER_INVOICE_ITEMS])
    ->controller(SupplierInvoiceItemController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('clinic.permission:'.Permission::CREATE_SUPPLIER_INVOICE_ITEMS)->name('store');
        Route::put('/{item}', 'update')->middleware('clinic.permission:'.Permission::UPDATE_SUPPLIER_INVOICE_ITEMS)->name('update');
        Route::delete('/{item}', 'destroy')->middleware('clinic.permission:'.Permission::UPDATE_SUPPLIER_INVOICE_ITEMS)->name('destroy');
    });
