<?php

use App\Http\Controllers\Clinic\Appointments\AppointmentController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Branch-scoped: every route needs an active membership of {branch} that grants the matching permission.
// No delete route: appointments move along named actions and final ones are archived and restored.
Route::prefix('clinics/{clinic}/branches/{branch}/appointments')->name('clinic.appointments.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'appointment' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_APPOINTMENTS])
    ->controller(AppointmentController::class)->group(function (): void {
        $guard = fn (string $permission): string => 'branch.permission:'.$permission;

        Route::get('/', 'index')->name('index');
        Route::get('/options', 'options')->name('options');
        Route::post('/', 'store')->middleware($guard(Permission::CREATE_APPOINTMENTS))->name('store');
        Route::put('/{appointment}', 'update')->middleware($guard(Permission::UPDATE_APPOINTMENTS))->name('update');
        foreach (['confirm', 'arrive', 'start', 'complete', 'no-show', 'expire'] as $action) {
            Route::patch("/{appointment}/{$action}", 'act')->defaults('action', $action)
                ->middleware($guard(Permission::UPDATE_APPOINTMENTS))->name(str_replace('-', '_', $action));
        }
        Route::patch('/{appointment}/cancel', 'act')->defaults('action', 'cancel')
            ->middleware($guard(Permission::CANCEL_APPOINTMENTS))->name('cancel');
        Route::patch('/{appointment}/archive', 'archive')->middleware($guard(Permission::ARCHIVE_APPOINTMENTS))->name('archive');
        Route::patch('/{appointment}/restore', 'restore')->middleware($guard(Permission::RESTORE_APPOINTMENTS))->name('restore');
    });
