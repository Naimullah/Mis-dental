<?php

use App\Http\Controllers\Clinic\Examinations\ExaminationController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('clinics/{clinic}/branches/{branch}/examinations')->name('clinic.examinations.')
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+', 'examination' => '[0-9]+'])
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_PATIENTS,
        'branch.permission:'.Permission::VIEW_EXAMINATIONS])
    ->controller(ExaminationController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/options', 'options')->name('options');
        Route::get('/{examination}', 'show')->name('show');
        Route::post('/', 'write')->name('create');
        Route::put('/{examination}', 'write')->name('update');
        Route::patch('/{examination}/sign', 'write')->name('sign');
        Route::patch('/{examination}/amend', 'write')->name('amend');
    });
