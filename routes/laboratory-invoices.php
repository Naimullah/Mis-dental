<?php

use App\Http\Controllers\Clinic\Management\LaboratoryInvoiceController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Table 151. A bill is voided, never deleted: there is no DELETE route.
Route::prefix('clinic/{clinic}/laboratory-invoices')->name('clinic.laboratory-invoices.')
    ->where(['clinic' => '[0-9]+', 'invoice' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'clinic.permission:'.Permission::VIEW_LABORATORY_INVOICES])
    ->controller(LaboratoryInvoiceController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('clinic.permission:'.Permission::CREATE_LABORATORY_INVOICES)->name('store');
        Route::put('/{invoice}', 'update')->middleware('clinic.permission:'.Permission::UPDATE_LABORATORY_INVOICES)->name('update');
        Route::patch('/{invoice}/approve', 'approve')->middleware('clinic.permission:'.Permission::APPROVE_LABORATORY_INVOICES)->name('approve');
        Route::patch('/{invoice}/void', 'void')->middleware('clinic.permission:'.Permission::VOID_LABORATORY_INVOICES)->name('void');
    });
