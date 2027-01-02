<?php

use App\Http\Controllers\Ingredients\IngredientController;
use App\Models\Permissions\Permission;
use Illuminate\Support\Facades\Route;

Route::prefix('platform/master-data/ingredients')->name('platform.master-data.ingredients.')
    ->middleware(['auth', 'cache.headers:private;no_store'])->where(['ingredient' => '[0-9]+'])
    ->controller(IngredientController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'write')->name('create');
        Route::put('/{ingredient}', 'write')->name('update');
        Route::delete('/{ingredient}', 'write')->name('delete');
        Route::patch('/{ingredient}/restore', 'write')->name('restore');
    });

Route::prefix('clinics/{clinic}/branches/{branch}/ingredients')->name('clinic.ingredients.')
    ->middleware(['auth', 'cache.headers:private;no_store', 'branch.permission:'.Permission::VIEW_BRANCH_INGREDIENTS])
    ->where(['clinic' => '[0-9]+', 'branch' => '[0-9]+'])->controller(IngredientController::class)->group(function (): void {
        Route::get('/', 'branch')->name('index');
    });
