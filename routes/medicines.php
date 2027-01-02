<?php

use App\Http\Controllers\Medicines\MedicineController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('platform/master-data/medicines')->name('platform.master-data.medicines.')
    ->middleware(['auth', 'cache.headers:private;no_store'])->where(['medicine' => '[0-9]+'])
    ->controller(MedicineController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'write')->name('create');
        Route::put('/{medicine}', 'write')->name('update');
        Route::delete('/{medicine}', 'write')->name('delete');
        Route::patch('/{medicine}/restore', 'write')->name('restore');
    });

Route::prefix('clinics/{clinic}/branches/{branch}/medicines')->name('clinic.medicines.')
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_BRANCH_MEDICINES])
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+'])->controller(MedicineController::class)->group(function (): void {
        Route::get('/', 'branch')->name('index');
        Route::post('/lookup', 'branch')->name('lookup');
    });
