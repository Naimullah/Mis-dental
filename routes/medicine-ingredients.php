<?php

use App\Http\Controllers\Medicines\MedicineIngredientController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('platform/master-data/medicine-ingredients')->name('platform.master-data.medicine-ingredients.')
    ->middleware(['auth', 'cache.headers:private;no_store'])->where(['medicine' => '[1-9][0-9]*', 'ingredient' => '[1-9][0-9]*'])
    ->controller(MedicineIngredientController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'write')->name('create');
        Route::put('/{medicine}/{ingredient}', 'write')->name('replace');
        Route::delete('/{medicine}/{ingredient}', 'write')->name('remove');
        Route::patch('/{medicine}/{ingredient}/restore', 'write')->name('restore');
    });

Route::prefix('clinics/{clinic}/branches/{branch}/medicine-ingredients')->name('clinic.medicine-ingredients.')
    ->middleware(['auth', 'cache.headers:private;no_store',
        'branch.permission:'.Permission::VIEW_BRANCH_MEDICINES,
        'branch.permission:'.Permission::VIEW_BRANCH_INGREDIENTS,
        'branch.permission:'.Permission::VIEW_BRANCH_MEDICINE_INGREDIENTS])
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+'])->controller(MedicineIngredientController::class)->group(function (): void {
        Route::get('/', 'branch')->name('index');
    });
