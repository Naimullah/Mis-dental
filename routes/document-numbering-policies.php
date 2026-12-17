<?php

use App\Http\Controllers\Clinic\DocumentNumberingPolicies\DocumentNumberingPolicyController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Branch-scoped: every route needs an active membership of {branch} that grants the matching permission. Clinic-wide
// policies (no branch) are listed here too, but changing one needs the permission at the clinic's main branch (the
// service checks it). No delete route: policies are archived and restored. Activate and deactivate need update.
Route::prefix('clinics/{clinic}/branches/{branch}/document-numbering-policies')->name('clinic.document_numbering_policies.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'policy' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_DOCUMENT_NUMBERING_POLICIES])
    ->controller(DocumentNumberingPolicyController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_DOCUMENT_NUMBERING_POLICIES)->name('store');
        Route::put('/{policy}', 'update')->middleware('branch.permission:'.Permission::UPDATE_DOCUMENT_NUMBERING_POLICIES)->name('update');
        Route::patch('/{policy}/activate', 'activate')->middleware('branch.permission:'.Permission::UPDATE_DOCUMENT_NUMBERING_POLICIES)->name('activate');
        Route::patch('/{policy}/deactivate', 'deactivate')->middleware('branch.permission:'.Permission::UPDATE_DOCUMENT_NUMBERING_POLICIES)->name('deactivate');
        Route::patch('/{policy}/archive', 'archive')->middleware('branch.permission:'.Permission::ARCHIVE_DOCUMENT_NUMBERING_POLICIES)->name('archive');
        Route::patch('/{policy}/restore', 'restore')->middleware('branch.permission:'.Permission::RESTORE_DOCUMENT_NUMBERING_POLICIES)->name('restore');
    });
