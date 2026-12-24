<?php

use App\Http\Controllers\Clinic\Finance\InvoiceItemController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Branch-scoped: every route needs the invoice and line view permissions; writes need their own. Removing a line of a
// draft is an update.
Route::prefix('clinics/{clinic}/branches/{branch}/invoices/{invoice}/items')->name('clinic.invoice_items.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'invoice' => '[0-9]+', 'item' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_INVOICES, 'branch.permission:'.Permission::VIEW_INVOICE_ITEMS])
    ->controller(InvoiceItemController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_INVOICE_ITEMS)->name('store');
        Route::put('/{item}', 'update')->middleware('branch.permission:'.Permission::UPDATE_INVOICE_ITEMS)->name('update');
        Route::delete('/{item}', 'remove')->middleware('branch.permission:'.Permission::UPDATE_INVOICE_ITEMS)->name('remove');
    });

// Teeth of one line. The same request field in the line form is checked against the same permissions by the service.
Route::prefix('clinics/{clinic}/branches/{branch}/invoices/{invoice}/items/{item}/teeth')->name('clinic.invoice_item_teeth.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'invoice' => '[0-9]+', 'item' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_INVOICES, 'branch.permission:'.Permission::VIEW_INVOICE_ITEMS,
        'branch.permission:'.Permission::VIEW_INVOICE_ITEM_TEETH])
    ->controller(InvoiceItemController::class)->group(function (): void {
        Route::get('/', 'teeth')->name('show');
        Route::put('/', 'setTeeth')->name('update');
    });
