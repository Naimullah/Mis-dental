<?php

use App\Http\Controllers\Clinic\DentalFindings\DentalFindingController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinics/{clinic}/branches/{branch}/dental-findings')->name('clinic.dental_findings.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'finding' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_PATIENTS,
        'branch.permission:'.Permission::VIEW_EXAMINATIONS, 'branch.permission:'.Permission::VIEW_DENTAL_FINDINGS])
    ->controller(DentalFindingController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/options', 'options')->name('options');
        Route::get('/{finding}', 'show')->name('show');
        Route::post('/', 'write')->name('create');
        Route::put('/{finding}', 'write')->name('update');
        Route::patch('/{finding}/withdraw', 'write')->name('withdraw');
    });
