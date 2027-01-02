<?php

use App\Http\Controllers\Clinic\DentistSchedules\DentistScheduleController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Branch-scoped: every route needs an active membership of {branch} that grants the matching permission.
// No delete route: schedules are archived and restored. Activate and deactivate need the update permission.
Route::prefix('clinics/{clinic}/branches/{branch}/dentist-schedules')->name('clinic.dentist_schedules.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'schedule' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_DENTIST_SCHEDULES])
    ->controller(DentistScheduleController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/time-off', 'requestTimeOff')->middleware('branch.permission:'.Permission::CREATE_DENTIST_SCHEDULES)->name('time-off');
        Route::patch('/time-off/{leave}/{action}', 'changeTimeOff')->whereNumber('leave')->whereIn('action', ['approved', 'cancelled'])
            ->middleware('branch.permission:'.Permission::UPDATE_DENTIST_SCHEDULES)->name('time-off.change');
        Route::get('/options', 'options')->name('options');
        Route::post('/', 'store')->middleware('branch.permission:'.Permission::CREATE_DENTIST_SCHEDULES)->name('store');
        Route::put('/{schedule}', 'update')->middleware('branch.permission:'.Permission::UPDATE_DENTIST_SCHEDULES)->name('update');
        Route::patch('/{schedule}/activate', 'activate')->middleware('branch.permission:'.Permission::UPDATE_DENTIST_SCHEDULES)->name('activate');
        Route::patch('/{schedule}/deactivate', 'deactivate')->middleware('branch.permission:'.Permission::UPDATE_DENTIST_SCHEDULES)->name('deactivate');
        Route::patch('/{schedule}/archive', 'archive')->middleware('branch.permission:'.Permission::ARCHIVE_DENTIST_SCHEDULES)->name('archive');
        Route::patch('/{schedule}/restore', 'restore')->middleware('branch.permission:'.Permission::RESTORE_DENTIST_SCHEDULES)->name('restore');
    });
