<?php

use App\Http\Controllers\Platform\IdentityDocumentTypes\IdentityDocumentTypeController;
use Illuminate\Support\Facades\Route;

// Table 092. Every route needs the view permission; writes need their own (create, update). Exports follow view.
// The platform owner or a role grant only: the local master-data open-access switch never applies.
Route::prefix('platform/master-data/identity-document-types')
    ->name('platform.master-data.identity-document-types.')
    ->middleware(['auth', 'can:platform.identity_document_types.view'])
    ->group(function () {
        Route::get('/', [IdentityDocumentTypeController::class, 'index'])->name('index');
        Route::post('/', [IdentityDocumentTypeController::class, 'store'])->middleware('can:platform.identity_document_types.create')->name('store');
        Route::get('/export/xlsx', [IdentityDocumentTypeController::class, 'exportXlsx'])->name('export.xlsx');
        Route::get('/export/pdf', [IdentityDocumentTypeController::class, 'exportPdf'])->name('export.pdf');
        Route::put('/{documentType}', [IdentityDocumentTypeController::class, 'update'])->whereNumber('documentType')->middleware('can:platform.identity_document_types.update')->name('update');
        Route::put('/{documentType}/translations', [IdentityDocumentTypeController::class, 'updateTranslations'])->whereNumber('documentType')->middleware('can:platform.identity_document_type_translations.view')->name('translations.update');
        Route::patch('/{documentType}/status', [IdentityDocumentTypeController::class, 'updateStatus'])->whereNumber('documentType')->middleware('can:platform.identity_document_types.update')->name('status.update');
    });
