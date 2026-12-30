<?php

use App\Http\Controllers\Clinic\Finance\PatientRefundController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Branch-scoped: every route needs an active membership of {branch} that grants the view permission; the service checks
// the action's own. One route per state change and no delete route: refunds are rejected, never removed.
Route::prefix('clinics/{clinic}/branches/{branch}/patient-refunds')->name('clinic.patient_refunds.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'refund' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_PATIENT_REFUNDS])
    ->controller(PatientRefundController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('/{refund}', 'update')->name('update');
        Route::patch('/{refund}/approve', 'approve')->name('approve');
        Route::patch('/{refund}/reject', 'reject')->name('reject');
        Route::patch('/{refund}/pay', 'pay')->name('pay');
    });
