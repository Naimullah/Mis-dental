<?php

use App\Http\Controllers\Clinic\Appointments\AppointmentHoldController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinics/{clinic}/branches/{branch}/appointment-holds')->name('clinic.appointment_holds.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'hold' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_APPOINTMENT_HOLDS])
    ->controller(AppointmentHoldController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/options', 'options')->name('options');
        Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_APPOINTMENT_HOLDS)->name('store');
        foreach (['convert', 'release', 'expire', 'archive', 'restore'] as $action) {
            Route::patch("/{hold}/{$action}", $action)->middleware('branch.permission:'.Permission::UPDATE_APPOINTMENT_HOLDS)->name($action);
        }
    });
