<?php

use App\Http\Controllers\Clinic\Management\LaboratoryInvoiceController;
use App\Http\Controllers\Clinic\Management\LaboratoryInvoiceItemController;
use App\Http\Controllers\Clinic\Management\LaboratoryPaymentController;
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

// Table 153. Lines of one bill; only a draft bill's lines can be changed or removed.
Route::prefix('clinic/{clinic}/laboratory-invoices/{invoice}/items')->name('clinic.laboratory-invoices.items.')
    ->where(['clinic' => '[0-9]+', 'invoice' => '[0-9]+', 'item' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'clinic.permission:'.Permission::VIEW_LABORATORY_INVOICES,
        'clinic.permission:'.Permission::VIEW_LABORATORY_INVOICE_ITEMS])
    ->controller(LaboratoryInvoiceItemController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('clinic.permission:'.Permission::CREATE_LABORATORY_INVOICE_ITEMS)->name('store');
        Route::put('/{item}', 'update')->middleware('clinic.permission:'.Permission::UPDATE_LABORATORY_INVOICE_ITEMS)->name('update');
        Route::delete('/{item}', 'destroy')->middleware('clinic.permission:'.Permission::UPDATE_LABORATORY_INVOICE_ITEMS)->name('destroy');
    });

Route::prefix('clinic/{clinic}/laboratory-invoices/{invoice}/payments')->name('clinic.laboratory-invoices.payments.')
    ->where(['clinic' => '[0-9]+', 'invoice' => '[0-9]+', 'payment' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'clinic.permission:'.Permission::VIEW_LABORATORY_INVOICES,
        'clinic.permission:'.Permission::VIEW_LABORATORY_PAYMENTS])
    ->controller(LaboratoryPaymentController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('clinic.permission:'.Permission::CREATE_LABORATORY_PAYMENTS)->name('store');
        Route::put('/{payment}', 'update')->middleware('clinic.permission:'.Permission::UPDATE_LABORATORY_PAYMENTS)->name('update');
        Route::patch('/{payment}/post', 'post')->middleware('clinic.permission:'.Permission::POST_LABORATORY_PAYMENTS)->name('post');
        Route::patch('/{payment}/reverse', 'reverse')->middleware('clinic.permission:'.Permission::REVERSE_LABORATORY_PAYMENTS)->name('reverse');
    });
