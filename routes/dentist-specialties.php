<?php

use App\Http\Controllers\Platform\Dentists\DentistSpecialtyController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Table 110. The list is shown on the clinic's dentist page; this saves one dentist's specialties.
Route::put('platform/tenants/clinics/{clinic}/dentists/{dentist}/specialties', [DentistSpecialtyController::class, 'update'])
    ->where(['clinic' => '[0-9]+', 'dentist' => '[0-9]+'])
    ->middleware(['auth', 'can:'.Permission::VIEW_DENTISTS, 'can:'.Permission::MANAGE_DENTIST_SPECIALTIES])
    ->name('platform.tenants.clinics.dentists.specialties.update');
