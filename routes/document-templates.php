<?php

use App\Http\Controllers\Clinic\Management\DocumentTemplateController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Table 118, clinic portal. Every query is limited to the clinic in the URL. No delete route.
Route::prefix('clinic/{clinic}/document-templates')
    ->name('clinic.document-templates.')
    ->where(['clinic' => '[0-9]+', 'template' => '[0-9]+'])
    ->middleware(['auth', 'clinic.permission:'.Permission::VIEW_DOCUMENT_TEMPLATES])
    ->controller(DocumentTemplateController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('clinic.permission:'.Permission::CREATE_DOCUMENT_TEMPLATES)->name('store');
        Route::put('/{template}', 'update')->middleware('clinic.permission:'.Permission::UPDATE_DOCUMENT_TEMPLATES)->name('update');
        Route::patch('/{template}/status', 'status')->middleware('clinic.permission:'.Permission::UPDATE_DOCUMENT_TEMPLATES)->name('status');
    });
