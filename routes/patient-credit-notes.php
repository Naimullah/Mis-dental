<?php

use App\Http\Controllers\Clinic\Finance\PatientCreditNoteController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Branch-scoped: every route needs an active membership of {branch} that grants the view permission; the service checks
// the action's own. One route per state change and no delete route: credit notes are cancelled, never removed.
Route::prefix('clinics/{clinic}/branches/{branch}/patient-credit-notes')->name('clinic.patient_credit_notes.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'note' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_PATIENT_CREDIT_NOTES])
    ->controller(PatientCreditNoteController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('/{note}', 'update')->name('update');
        Route::patch('/{note}/approve', 'approve')->name('approve');
        Route::patch('/{note}/post', 'post')->name('post');
        Route::patch('/{note}/cancel', 'cancel')->name('cancel');
    });
