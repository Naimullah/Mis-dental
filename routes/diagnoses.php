<?php

use App\Http\Controllers\Clinic\Diagnoses\DiagnosisController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinics/{clinic}/branches/{branch}/diagnoses')->name('clinic.diagnoses.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'diagnosis' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_PATIENTS,
        'branch.permission:'.Permission::VIEW_DIAGNOSES])
    ->controller(DiagnosisController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/options', 'options')->name('options');
        Route::get('/{diagnosis}', 'show')->name('show');
        Route::post('/', 'write')->name('create');
        Route::patch('/{diagnosis}/confirm', 'write')->name('confirm');
        Route::patch('/{diagnosis}/resolve', 'write')->name('resolve');
        Route::patch('/{diagnosis}/void', 'write')->name('void');
    });
