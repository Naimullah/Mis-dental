<?php

use App\Http\Controllers\Clinic\AppointmentEvents\AppointmentEventController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Read-only and branch-scoped: an active membership of {branch} must grant the event view and the appointment view
// permissions. There is deliberately no create, update or delete route: events are written only by the appointment
// actions, in the same transaction as the change.
Route::prefix('clinics/{clinic}/branches/{branch}/appointment-events')->name('clinic.appointment_events.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_APPOINTMENT_EVENTS, 'branch.permission:'.Permission::VIEW_APPOINTMENTS])
    ->get('/', [AppointmentEventController::class, 'index'])->name('index');
