<?php

use App\Http\Controllers\Platform\Dentists\DentistCompetencyController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

// Table 111. The list is shown on the clinic's dentist page; this saves one dentist's service competencies.
Route::put('platform/tenants/clinics/{clinic}/dentists/{dentist}/competencies', [DentistCompetencyController::class, 'update'])
    ->where(['clinic' => '[0-9]+', 'dentist' => '[0-9]+'])
    ->middleware(['auth', 'can:'.Permission::VIEW_DENTISTS, 'can:'.Permission::MANAGE_DENTIST_SERVICE_COMPETENCIES])
    ->name('platform.tenants.clinics.dentists.competencies.update');
