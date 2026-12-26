<?php

use App\Http\Controllers\Clinic\Finance\DoctorCommissionEntryController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinics/{clinic}/branches/{branch}/doctor-commission-entries')->name('clinic.doctor_commission_entries.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'entry' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_DOCTOR_COMMISSION_ENTRIES])
    ->controller(DoctorCommissionEntryController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/accrue', 'accrue')->middleware('branch.permission:'.Permission::CREATE_DOCTOR_COMMISSION_ENTRIES)->name('accrue');
        foreach (['approve' => Permission::APPROVE_DOCTOR_COMMISSION_ENTRIES, 'pay' => Permission::PAY_DOCTOR_COMMISSION_ENTRIES,
            'reverse' => Permission::REVERSE_DOCTOR_COMMISSION_ENTRIES] as $action => $permission) {
            Route::post('/{entry}/'.$action, 'transition')->name($action)
                ->middleware(['branch.permission:'.Permission::UPDATE_DOCTOR_COMMISSION_ENTRIES, 'branch.permission:'.$permission]);
        }
    });
