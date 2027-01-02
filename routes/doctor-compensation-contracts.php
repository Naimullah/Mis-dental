<?php

use App\Http\Controllers\Clinic\Finance\DoctorCompensationContractController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinic/{clinic}/doctor-compensation-contracts')->name('clinic.doctor-compensation-contracts.')
    ->middleware(['auth', 'clinic.permission:'.Permission::VIEW_DOCTOR_COMPENSATION_CONTRACTS, 'cache.headers:private;no_store'])
    ->controller(DoctorCompensationContractController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'save')->middleware('clinic.permission:'.Permission::CREATE_DOCTOR_COMPENSATION_CONTRACTS)->name('create');
        Route::put('/{contract}', 'save')->whereNumber('contract')->middleware('clinic.permission:'.Permission::UPDATE_DOCTOR_COMPENSATION_CONTRACTS)->name('update');
    });
